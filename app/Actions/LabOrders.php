<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\LabFlag;
use App\Enums\LabOrderStatus;
use App\Enums\SaleLineKind;
use App\Models\Admission;
use App\Models\LabOrder;
use App\Models\LabOrderResult;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\User;
use App\Models\Visit;
use App\Support\AuditTrail;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Lab and radiology orders: ordered from a visit or an admission (or at the
 * desk for a walk-in test), worked in the lab (in progress), results entered
 * per parameter against the range the test had then, flagged out of range,
 * and reported (signed). An outside lab's report can be attached. Once
 * reported, a value is corrected by amendment. Billing is the visit's (or
 * the admission's running bill), never a separate bill per test.
 */
class LabOrders
{
    public const DISK = 'local';

    public static function order(Patient $patient, LabTest $test, ?Visit $visit, ?Admission $admission, ?int $doctorEmployeeId, User $user): LabOrder
    {
        if ($test->shop_id !== $patient->shop_id || ! $test->is_active) {
            throw ValidationException::withMessages(['test' => 'Choose one of your tests.']);
        }

        return DB::transaction(function () use ($patient, $test, $visit, $admission, $doctorEmployeeId, $user) {
            $order = new LabOrder([
                'patient_id' => $patient->id,
                'visit_id' => $visit?->id,
                'admission_id' => $admission?->id,
                'lab_test_id' => $test->id,
                'test_name' => $test->name,
                'kind' => $test->kind,
                'price' => $test->price,
                'employee_id' => $doctorEmployeeId ?? $visit?->employee_id ?? $admission?->employee_id,
                'user_id' => $user->id,
            ]);
            $order->shop_id = $patient->shop_id;
            $order->status = LabOrderStatus::Ordered;
            $order->save();

            // One row per parameter, with the range read at the time of ordering.
            foreach ($test->parameters as $i => $parameter) {
                $result = new LabOrderResult([
                    'lab_order_id' => $order->id,
                    'lab_test_parameter_id' => $parameter->id,
                    'name' => $parameter->name,
                    'unit' => $parameter->unit,
                    'range_low' => $parameter->range_low,
                    'range_high' => $parameter->range_high,
                    'range_text' => $parameter->range_text,
                    'sort_order' => $i,
                ]);
                $result->shop_id = $patient->shop_id;
                $result->save();
            }

            AuditTrail::record($order, AccessAction::Created, $test->name, $user);

            // An inpatient's test goes on their running bill now.
            if ($admission !== null && $admission->isOpen() && (float) $order->price > 0) {
                Admissions::charge($admission, [self::billLine($order)], $user, fn ($sale) => $order->forceFill(['sale_id' => $sale->id])->save());
            }

            return $order;
        });
    }

    public static function start(LabOrder $order): void
    {
        if ($order->status !== LabOrderStatus::Ordered) {
            throw ValidationException::withMessages(['order' => 'Only an ordered test can be started.']);
        }

        $order->forceFill(['status' => LabOrderStatus::InProgress])->save();
    }

    public static function cancel(LabOrder $order, User $user): void
    {
        if ($order->isSigned() || $order->sale_id !== null) {
            throw ValidationException::withMessages(['order' => 'A reported or billed test can\'t be cancelled.']);
        }

        $order->forceFill(['status' => LabOrderStatus::Cancelled])->save();
        AuditTrail::record($order, AccessAction::Updated, 'Cancelled', $user);
    }

    /**
     * Enters results while the order isn't reported: values by result id,
     * each flagged against its range.
     *
     * @param  array<int|string, mixed>  $values
     */
    public static function enter(LabOrder $order, array $values, ?string $note, User $user): void
    {
        if ($order->isSigned()) {
            throw ValidationException::withMessages(['order' => 'This report is signed: correct a value with an amendment.']);
        }

        if ($order->status === LabOrderStatus::Cancelled) {
            throw ValidationException::withMessages(['order' => 'This test was cancelled.']);
        }

        DB::transaction(function () use ($order, $values, $note, $user) {
            foreach ($order->results as $result) {
                if (! array_key_exists($result->id, $values)) {
                    continue;
                }

                $value = trim((string) $values[$result->id]);
                $result->forceFill(['value' => $value === '' ? null : mb_substr($value, 0, 100), 'flag' => self::flagFor($result, $value)])->save();
            }

            $note = trim((string) $note);
            $order->forceFill([
                'result_note' => $note === '' ? null : mb_substr($note, 0, 2000),
                'status' => $order->status === LabOrderStatus::Ordered ? LabOrderStatus::InProgress : $order->status,
            ])->save();

            AuditTrail::record($order, AccessAction::Updated, 'Results entered', $user);
        });
    }

    /** Keeps an outside lab's report or a scan image with the order, on the private disk. */
    public static function attach(LabOrder $order, UploadedFile $file, ?string $outsourcedTo, User $user): void
    {
        if ($order->isSigned()) {
            throw ValidationException::withMessages(['order' => 'This report is signed: the attachment stays as it was.']);
        }

        $old = $order->attachment_path;
        $path = $file->store('health/'.$order->shop_id.'/lab', self::DISK);

        $order->forceFill([
            'attachment_path' => $path,
            'attachment_name' => mb_substr($file->getClientOriginalName(), 0, 150),
            'outsourced_to' => trim((string) $outsourcedTo) === '' ? $order->outsourced_to : mb_substr(trim((string) $outsourcedTo), 0, 100),
        ])->save();

        if ($old !== null) {
            Storage::disk(self::DISK)->delete($old);
        }

        AuditTrail::record($order, AccessAction::Updated, 'Report attached', $user);
    }

    /** Reports the result: done and signed, so it can be shared and only amended after. */
    public static function sign(LabOrder $order, User $user): void
    {
        $hasResult = $order->attachment_path !== null || $order->result_note !== null || $order->results->contains(fn (LabOrderResult $r) => $r->value !== null);

        if (! $hasResult) {
            throw ValidationException::withMessages(['order' => 'Enter a result or attach the report before signing it.']);
        }

        ClinicalRecords::sign($order, $user, ['status' => LabOrderStatus::Done]);
    }

    public static function amendResult(LabOrder $order, LabOrderResult $result, string $value, string $reason, User $user): void
    {
        if ($result->lab_order_id !== $order->id) {
            throw ValidationException::withMessages(['value' => 'That result is on another test.']);
        }

        DB::transaction(function () use ($order, $result, $value, $reason, $user) {
            $value = trim($value);
            ClinicalRecords::amend($order, 'value', $value, $reason, $user, $result, $result->name);
            ClinicalRecords::amendQuietly($result, ['flag' => self::flagFor($result, $value)]);
        });
    }

    /** A walk-in test (no visit, no admission): its own bill on the payer's account. */
    public static function billAlone(LabOrder $order, float $amountPaid, ?string $method, ?int $accountId, User $user): Sale
    {
        if ($order->visit_id !== null || $order->admission_id !== null || $order->sale_id !== null || $order->status === LabOrderStatus::Cancelled) {
            throw ValidationException::withMessages(['order' => 'This test is billed with its visit or admission, or already billed.']);
        }

        return DB::transaction(function () use ($order, $amountPaid, $method, $accountId, $user) {
            $sale = CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $order->patient->customer_id, userId: $user->id,
                saleDate: Carbon::now('Asia/Karachi')->toDateString(), amountPaid: max(0.0, round($amountPaid, 2)), shopId: $order->shop_id,
                paymentMethod: $method, shopAccountId: $accountId, services: [self::billLine($order)]);
            $order->forceFill(['sale_id' => $sale->id])->save();

            return $sale;
        });
    }

    /** The test as a line on a bill. */
    public static function billLine(LabOrder $order): array
    {
        return [
            'kind' => SaleLineKind::Custom->value,
            'name' => $order->test_name,
            'unit_price' => (string) (float) $order->price,
            'quantity' => 1,
        ];
    }

    /** High or low against a numeric range; "abnormal" is the lab's own call, never guessed from text. */
    public static function flagFor(LabOrderResult $result, string $value): ?LabFlag
    {
        $value = trim($value);

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return match (true) {
            $result->range_low !== null && $number < (float) $result->range_low => LabFlag::Low,
            $result->range_high !== null && $number > (float) $result->range_high => LabFlag::High,
            $result->range_low !== null || $result->range_high !== null => LabFlag::Normal,
            default => null,
        };
    }
}
