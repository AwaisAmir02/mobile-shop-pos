<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\ClinicalStatus;
use App\Enums\LabOrderStatus;
use App\Enums\SaleLineKind;
use App\Models\Admission;
use App\Models\Appointment;
use App\Models\EmergencyArrival;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\Icd10;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An OPD visit from the doctor calling the patient in to the bill. The
 * doctor writes the record while it's open; signing locks it (amendments
 * after that, ClinicalRecords). The front desk bills it: the consultation
 * at the doctor's fee (their share is worked out from it), procedures from
 * the service menu, and the visit's unbilled tests, all on the payer's
 * account, through the same sale, receipt and dues as any other bill.
 * An emergency arrival's visit is billed the same way, at the hospital's
 * emergency fee; if the patient was admitted from the ER, the bill goes on
 * the admission's running bill, to settle at discharge.
 */
class Visits
{
    /** The fields the doctor writes; the rest of the visit is the desk's. */
    public const RECORD_FIELDS = ['complaint', 'bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'weight', 'sugar',
        'examination', 'diagnosis', 'icd_code', 'icd_label', 'advice', 'follow_up_on'];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'complaint' => ['nullable', 'string', 'max:2000'],
            'bp_systolic' => ['nullable', 'integer', 'min:40', 'max:300'],
            'bp_diastolic' => ['nullable', 'integer', 'min:20', 'max:200'],
            'pulse' => ['nullable', 'integer', 'min:20', 'max:250'],
            'temperature' => ['nullable', 'numeric', 'min:90', 'max:110'],
            'weight' => ['nullable', 'numeric', 'min:0.5', 'max:400'],
            'sugar' => ['nullable', 'numeric', 'min:10', 'max:900'],
            'examination' => ['nullable', 'string', 'max:4000'],
            'diagnosis' => ['nullable', 'string', 'max:2000'],
            'icd_code' => ['nullable', 'string', 'max:10'],
            'icd_label' => ['nullable', 'string', 'max:150'],
            'advice' => ['nullable', 'string', 'max:4000'],
            'follow_up_on' => ['nullable', 'date'],
        ];
    }

    /** The doctor calls the patient in: from their appointment or token, or straight in. */
    public static function start(Patient $patient, ?int $doctorEmployeeId, ?Appointment $appointment, User $user): Visit
    {
        return DB::transaction(function () use ($patient, $doctorEmployeeId, $appointment, $user) {
            if ($appointment !== null) {
                if ($appointment->patient_id !== $patient->id) {
                    throw ValidationException::withMessages(['appointment' => 'That appointment is for another patient.']);
                }

                $existing = Visit::withoutGlobalScopes()->where('appointment_id', $appointment->id)->first();

                if ($existing !== null) {
                    return $existing;
                }

                if (in_array($appointment->status, [AppointmentStatus::Booked, AppointmentStatus::Waiting], true)) {
                    Appointments::move($appointment, AppointmentStatus::InService);
                }

                $doctorEmployeeId ??= $appointment->employee_id;
            }

            $doctor = Doctors::forEmployee($patient->shop_id, $doctorEmployeeId);

            $visit = new Visit([
                'patient_id' => $patient->id,
                'employee_id' => $doctorEmployeeId,
                'department_id' => $doctor?->department_id,
                'appointment_id' => $appointment?->id,
                'visited_at' => now(),
                'user_id' => $user->id,
            ]);
            $visit->shop_id = $patient->shop_id;
            $visit->save();

            AuditTrail::record($visit, AccessAction::Created, null, $user);

            return $visit;
        });
    }

    /** Saves the doctor's record while the visit is open. */
    public static function save(Visit $visit, array $fields, User $user): Visit
    {
        if ($visit->isSigned()) {
            throw ValidationException::withMessages(['visit' => 'This visit is signed: correct it with an amendment.']);
        }

        $data = array_intersect_key($fields, array_flip(self::RECORD_FIELDS));

        foreach ($data as $key => $value) {
            $data[$key] = is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value);
        }

        if (array_key_exists('icd_code', $data)) {
            $data['icd_code'] = Icd10::normalize($data['icd_code']);

            if ($data['icd_code'] !== null && ! Icd10::isValid($data['icd_code'])) {
                throw ValidationException::withMessages(['icd_code' => 'That isn\'t an ICD-10 code (like J06.9).']);
            }

            $label = mb_substr((string) ($data['icd_label'] ?? Icd10::label($data['icd_code']) ?? ''), 0, 150);
            $data['icd_label'] = $data['icd_code'] === null || $label === '' ? null : $label;
        }

        $visit->fill($data);
        $changed = array_keys($visit->getDirty());
        $visit->save();

        if ($changed !== []) {
            AuditTrail::record($visit, AccessAction::Updated, mb_substr(implode(', ', $changed), 0, 150), $user);
        }

        return $visit;
    }

    public static function sign(Visit $visit, User $user): void
    {
        ClinicalRecords::sign($visit, $user, ['status' => ClinicalStatus::Signed]);
    }

    /** Whether the record may show on the patient's online link. Not a clinical field, so it stays switchable after signing. */
    public static function setPrivate(Visit $visit, bool $private, User $user): void
    {
        $visit->forceFill(['is_private' => $private])->save();
        AuditTrail::record($visit, AccessAction::AccessChanged, $private ? 'Kept off the online link' : 'Allowed on the online link', $user);
    }

    /** What seeing the doctor costs: the booked service's price, else the doctor's fee; in the ER, the emergency fee if the hospital set one. */
    public static function fee(Visit $visit): float
    {
        if (self::arrival($visit) !== null) {
            $erFee = (float) Shop::query()->whereKey($visit->shop_id)->value('er_fee');

            if ($erFee > 0) {
                return $erFee;
            }
        }

        $booked = $visit->appointment_id ? (float) (Appointment::withoutGlobalScopes()->with('services')->find($visit->appointment_id)?->services->first()?->price ?? 0) : 0.0;

        return $booked > 0 ? $booked : (float) (Doctors::forEmployee($visit->shop_id, $visit->employee_id)?->consultation_fee ?? 0);
    }

    /** The emergency arrival this visit is the record of, if any. */
    public static function arrival(Visit $visit): ?EmergencyArrival
    {
        return EmergencyArrival::withoutGlobalScopes()->where('visit_id', $visit->id)->first(['id', 'admission_id', 'er_no']);
    }

    /** The open admission an ER visit's bill goes on, when the patient was admitted from the ER. */
    public static function admissionFor(Visit $visit): ?Admission
    {
        $admissionId = self::arrival($visit)?->admission_id;

        return $admissionId ? Admission::withoutGlobalScopes()->open()->find($admissionId) : null;
    }

    /**
     * The visit's bill on the payer's account. $procedures are service-menu
     * items done in the room; the visit's tests not billed yet join them.
     *
     * @param  list<array{service_item_id: int, price?: mixed}>  $procedures
     */
    public static function bill(Visit $visit, array $procedures, float $discount, float $amountPaid, ?string $method, ?int $accountId, User $user): Sale
    {
        if ($visit->sale_id !== null) {
            throw ValidationException::withMessages(['visit' => 'This visit is already billed.']);
        }

        return DB::transaction(function () use ($visit, $procedures, $discount, $amountPaid, $method, $accountId, $user) {
            $visit = Visit::withoutGlobalScopes()->with('patient')->lockForUpdate()->findOrFail($visit->id);
            $appointment = $visit->appointment_id ? Appointment::withoutGlobalScopes()->with('services')->find($visit->appointment_id) : null;
            $doctor = Doctors::forEmployee($visit->shop_id, $visit->employee_id);
            $fee = self::fee($visit);
            $emergency = self::arrival($visit) !== null;
            $admission = $emergency ? self::admissionFor($visit) : null;
            $performer = $visit->employee_id ? (string) $visit->employee_id : '';

            $lines = [[
                'kind' => SaleLineKind::Consultation->value,
                'name' => ($emergency ? Opd::EMERGENCY : Opd::CONSULTATION).($doctor ? ' · '.$doctor->displayName() : ''),
                'unit_price' => (string) (float) $fee,
                'quantity' => 1,
                'performed_by' => $performer,
            ]];

            foreach ($procedures as $procedure) {
                $lines[] = [
                    'kind' => SaleLineKind::Service->value,
                    'service_item_id' => (int) $procedure['service_item_id'],
                    'unit_price' => isset($procedure['price']) && $procedure['price'] !== '' ? (string) $procedure['price'] : null,
                    'quantity' => 1,
                    'performed_by' => $performer,
                ];
            }

            $labs = LabOrder::withoutGlobalScopes()->where('visit_id', $visit->id)->whereNull('sale_id')
                ->where('status', '!=', LabOrderStatus::Cancelled->value)->orderBy('id')->lockForUpdate()->get();

            foreach ($labs as $lab) {
                $lines[] = LabOrders::billLine($lab);
            }

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: max(0.0, round($discount, 2)),
                customerId: $visit->patient->customer_id,
                userId: $user->id,
                saleDate: Carbon::now('Asia/Karachi')->toDateString(),
                amountPaid: $admission !== null ? 0.0 : max(0.0, round($amountPaid, 2)),
                shopId: $visit->shop_id,
                attributes: $admission !== null ? ['admission_id' => $admission->id] : [],
                paymentMethod: $admission !== null ? null : $method,
                shopAccountId: $admission !== null ? null : $accountId,
                services: $lines,
            );

            $visit->forceFill(['sale_id' => $sale->id])->save();
            LabOrder::withoutGlobalScopes()->whereIn('id', $labs->modelKeys())->update(['sale_id' => $sale->id]);

            if ($appointment !== null && $appointment->status->isOpen()) {
                Appointments::billed($appointment, $sale);
            }

            return $sale;
        });
    }
}
