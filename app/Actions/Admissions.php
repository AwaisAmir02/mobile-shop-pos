<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\AdmissionStatus;
use App\Enums\BedStatus;
use App\Enums\DischargeType;
use App\Enums\RecordStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleStatus;
use App\Models\Admission;
use App\Models\Bed;
use App\Models\BedStay;
use App\Models\Customer;
use App\Models\CustomerDeposit;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\Icd10;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inpatients (IPD): admitted to a bed under a doctor, with an advance
 * deposit; charges (procedures, tests, medicines, operations) go on the
 * payer account as they happen, each an unpaid bill marked with the
 * admission, so the running bill is those bills plus the room days so far.
 * Discharge bills the room days, applies the advance to what is owed and
 * frees the bed for cleaning. The discharge summary lives on the admission
 * (AdmissionSummaries).
 *
 * Room days are 24-hour blocks from admission (one at least), each charged
 * at the rate of the bed the patient was in when the block began.
 */
class Admissions
{
    public static function admit(Patient $patient, int $bedId, ?int $doctorEmployeeId, ?int $departmentId, ?string $reason, ?string $icdCode, float $advance,
        ?string $method, ?int $accountId, User $user, ?CarbonInterface $at = null): Admission
    {
        return DB::transaction(function () use ($patient, $bedId, $doctorEmployeeId, $departmentId, $reason, $icdCode, $advance, $method, $accountId, $user, $at) {
            if (Admission::withoutGlobalScopes()->where('patient_id', $patient->id)->open()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['patient' => $patient->name.' is already admitted.']);
            }

            $bed = self::freeBed($patient->shop_id, $bedId);
            $doctor = Doctors::forEmployee($patient->shop_id, $doctorEmployeeId);
            $code = Icd10::normalize($icdCode);

            if ($code !== null && ! Icd10::isValid($code)) {
                throw ValidationException::withMessages(['icdCode' => 'That isn\'t an ICD-10 code (like J18.9).']);
            }

            $at = $at ? Carbon::instance($at) : now();
            $admission = new Admission([
                'patient_id' => $patient->id,
                'customer_id' => $patient->customer_id,
                'employee_id' => $doctorEmployeeId,
                'department_id' => $departmentId ?? $doctor?->department_id,
                'admitted_at' => $at,
                'reason' => trim((string) $reason) === '' ? null : mb_substr(trim((string) $reason), 0, 1000),
                'icd_code' => $code,
                'icd_label' => Icd10::label($code),
                'user_id' => $user->id,
            ]);
            $admission->shop_id = $patient->shop_id;
            $admission->admission_no = self::nextNumber($patient->shop_id);
            $admission->save();

            self::openStay($admission, $bed, $at);

            if ($advance > 0) {
                $deposit = CustomerDeposits::receive(Customer::withoutGlobalScopes()->findOrFail($patient->customer_id), $advance, $at->copy()->timezone('Asia/Karachi')->toDateString(),
                    $method, $accountId, $user->id, note: 'Advance for '.$admission->admission_no);
                $admission->forceFill(['customer_deposit_id' => $deposit->id])->save();
            }

            AuditTrail::record($admission, AccessAction::Created, null, $user);
            EmergencyArrivals::admitted($admission, $user);

            return $admission;
        });
    }

    /** Moves the patient to another bed; the one they leave goes for cleaning. */
    public static function transfer(Admission $admission, int $bedId, User $user, ?CarbonInterface $at = null): Admission
    {
        self::assertOpen($admission);

        return DB::transaction(function () use ($admission, $bedId, $user, $at) {
            $bed = self::freeBed($admission->shop_id, $bedId);
            $at = $at ? Carbon::instance($at) : now();
            self::closeStay($admission, $at);
            self::openStay($admission, $bed, $at);
            AuditTrail::record($admission, AccessAction::Updated, 'Moved to '.$bed->fullLabel(), $user);

            return $admission;
        });
    }

    /**
     * Puts charges on the admission's running bill: one unpaid bill on the
     * payer account, marked with the admission. $then runs with the sale.
     *
     * @param  list<array<string, mixed>>  $services  service lines (ServiceLines)
     */
    public static function charge(Admission $admission, array $services, User $user, ?Closure $then = null): Sale
    {
        self::assertOpen($admission);

        return DB::transaction(function () use ($admission, $services, $user, $then) {
            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0,
                customerId: $admission->customer_id,
                userId: $user->id,
                saleDate: Carbon::now('Asia/Karachi')->toDateString(),
                amountPaid: 0,
                shopId: $admission->shop_id,
                attributes: ['admission_id' => $admission->id],
                services: $services,
            );

            if ($then !== null) {
                $then($sale);
            }

            return $sale;
        });
    }

    /**
     * The room days so far (or to $until), grouped by bed and rate.
     *
     * @return list<array{label: string, days: int, rate: float}>
     */
    public static function roomDays(Admission $admission, ?CarbonInterface $until = null): array
    {
        $stays = BedStay::withoutGlobalScopes()->with('bed.room.ward')->where('admission_id', $admission->id)->orderBy('from_at')->get();

        if ($stays->isEmpty()) {
            return [];
        }

        $start = Carbon::instance($admission->admitted_at);
        $end = Carbon::instance($until ?? $admission->discharged_at ?? now());
        $blocks = max(1, (int) ceil(max(0, $start->diffInMinutes($end)) / 1440));
        $groups = [];

        for ($i = 0; $i < $blocks; $i++) {
            $at = $start->copy()->addDays($i);
            $stay = $stays->last(fn (BedStay $s) => $s->from_at->lte($at)) ?? $stays->first();
            $key = $stay->bed_id.'|'.$stay->daily_rate;
            $groups[$key] ??= ['label' => $stay->bed?->fullLabel() ?? 'Bed', 'days' => 0, 'rate' => (float) $stay->daily_rate];
            $groups[$key]['days']++;
        }

        return array_values($groups);
    }

    /**
     * Where the bill stands: what the charges came to, the room days not
     * billed yet, what was paid on them and the advance still held.
     *
     * @return array{charges: float, room: float, paid: float, held: float, balance: float, sales: Collection<int, Sale>}
     */
    public static function runningBill(Admission $admission): array
    {
        $sales = Sale::withoutGlobalScopes()->with('items')->withSum('payments', 'amount')
            ->where('admission_id', $admission->id)->where('status', '!=', SaleStatus::Cancelled->value)->orderBy('id')->get();
        $charges = round((float) $sales->sum('total'), 2);
        $paid = round((float) $sales->sum(fn (Sale $s) => $s->amountPaid()), 2);
        $room = $admission->isOpen() ? round(array_sum(array_map(fn ($r) => $r['days'] * $r['rate'], self::roomDays($admission))), 2) : 0.0;
        $held = CustomerDeposits::heldFor($admission->customer_id);

        return ['charges' => $charges, 'room' => $room, 'paid' => $paid, 'held' => $held, 'balance' => round($charges + $room - $paid, 2), 'sales' => $sales];
    }

    /** Bills the room days, applies the advance, frees the bed. */
    public static function discharge(Admission $admission, DischargeType $type, User $user, ?CarbonInterface $at = null): Admission
    {
        self::assertOpen($admission);

        return DB::transaction(function () use ($admission, $type, $user, $at) {
            $admission = Admission::withoutGlobalScopes()->lockForUpdate()->findOrFail($admission->id);
            $at = $at ? Carbon::instance($at) : now();

            if ($at->lt($admission->admitted_at)) {
                throw ValidationException::withMessages(['dischargedAt' => 'Discharge can\'t be before admission.']);
            }

            $lines = array_map(fn (array $r) => [
                'kind' => SaleLineKind::Custom->value,
                'name' => 'Room charges · '.$r['label'],
                'unit_price' => (string) $r['rate'],
                'quantity' => $r['days'],
            ], array_values(array_filter(self::roomDays($admission, $at), fn ($r) => $r['rate'] > 0)));

            if ($lines !== []) {
                self::charge($admission, $lines, $user);
            }

            self::closeStay($admission, $at);
            MedicationOrders::stopAll($admission, $user, $at);
            $admission->forceFill(['status' => AdmissionStatus::Discharged, 'discharged_at' => $at, 'discharge_type' => $type])->save();
            self::applyAdvance($admission, $user);
            AuditTrail::record($admission, AccessAction::Updated, 'Discharged ('.$type->label().')', $user);

            return $admission;
        });
    }

    /** Admitted by mistake: only before anything was charged. */
    public static function cancel(Admission $admission, User $user): void
    {
        self::assertOpen($admission);

        if (Sale::withoutGlobalScopes()->where('admission_id', $admission->id)->where('status', '!=', SaleStatus::Cancelled->value)->exists()) {
            throw ValidationException::withMessages(['admission' => 'This admission has charges: cancel those bills first, or discharge it.']);
        }

        DB::transaction(function () use ($admission, $user) {
            $stay = BedStay::withoutGlobalScopes()->where('admission_id', $admission->id)->whereNull('to_at')->first();
            $stay?->forceFill(['to_at' => now()])->save();
            MedicationOrders::stopAll($admission, $user);
            Bed::withoutGlobalScopes()->whereKey($stay?->bed_id)->update(['status' => BedStatus::Free->value]);
            $admission->forceFill(['status' => AdmissionStatus::Cancelled])->save();
            AuditTrail::record($admission, AccessAction::Updated, 'Cancelled', $user);
        });
    }

    /** "IPD-000001", counted per shop. */
    public static function nextNumber(int $shopId): string
    {
        $last = Admission::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->orderByDesc('id')->value('admission_no');

        return 'IPD-'.str_pad((string) ((int) substr((string) $last, 4) + 1), 6, '0', STR_PAD_LEFT);
    }

    /** The advance pays the admission's bills, oldest first, as far as it goes. */
    protected static function applyAdvance(Admission $admission, User $user): void
    {
        $deposits = CustomerDeposit::withoutGlobalScopes()->where('customer_id', $admission->customer_id)->where('status', RecordStatus::Active->value)
            ->orderByRaw('id = ? desc', [(int) $admission->customer_deposit_id])->orderBy('id')->get();
        $sales = Sale::withoutGlobalScopes()->withSum('payments', 'amount')->where('admission_id', $admission->id)->where('status', '!=', SaleStatus::Cancelled->value)->orderBy('id')->get();

        foreach ($sales as $sale) {
            $due = $sale->amountDue();

            foreach ($deposits as $deposit) {
                $left = $deposit->remaining();

                if ($due <= 0) {
                    break;
                }

                if ($left <= 0) {
                    continue;
                }

                $use = round(min($due, $left), 2);
                CustomerDeposits::spend($sale, $deposit->id, $use, $user->id);
                $due = round($due - $use, 2);
            }
        }
    }

    protected static function freeBed(int $shopId, int $bedId): Bed
    {
        $bed = Bed::withoutGlobalScopes()->with('room.ward')->where('shop_id', $shopId)->lockForUpdate()->find($bedId);

        if ($bed === null) {
            throw ValidationException::withMessages(['bedId' => 'Choose one of your beds.']);
        }

        if ($bed->status !== BedStatus::Free || BedStay::withoutGlobalScopes()->where('bed_id', $bed->id)->whereNull('to_at')->exists()) {
            throw ValidationException::withMessages(['bedId' => $bed->fullLabel().' isn\'t free.']);
        }

        return $bed;
    }

    protected static function openStay(Admission $admission, Bed $bed, Carbon $at): void
    {
        $stay = new BedStay(['admission_id' => $admission->id, 'bed_id' => $bed->id, 'daily_rate' => $bed->room?->daily_rate ?? 0, 'from_at' => $at]);
        $stay->shop_id = $admission->shop_id;
        $stay->save();
    }

    protected static function closeStay(Admission $admission, Carbon $at): void
    {
        $stay = BedStay::withoutGlobalScopes()->where('admission_id', $admission->id)->whereNull('to_at')->lockForUpdate()->first();

        if ($stay !== null) {
            $stay->forceFill(['to_at' => $at])->save();
            Bed::withoutGlobalScopes()->whereKey($stay->bed_id)->update(['status' => BedStatus::Cleaning->value]);
        }
    }

    protected static function assertOpen(Admission $admission): void
    {
        if (! $admission->isOpen()) {
            throw ValidationException::withMessages(['admission' => $admission->admission_no.' is '.strtolower($admission->status->label()).'.']);
        }
    }
}
