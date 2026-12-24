<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\MedicineFrequency;
use App\Enums\MedicineRoute;
use App\Models\Admission;
use App\Models\MedicationOrder;
use App\Models\Product;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The doctor's medicine orders for an inpatient (the drug chart). An order
 * names the ordering doctor, who may differ from who types it (a nurse
 * taking a phone order); both are kept. Orders are never edited: a change
 * is a stop and a new order, so the chart shows what stood at every moment.
 * Ordering moves no stock and bills nothing: medicines go on the bill from
 * the admission's charges or the dispensary, as before.
 */
class MedicationOrders
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'product_id' => ['nullable', 'integer'],
            'medicine' => ['nullable', 'string', 'max:150'],
            'dose' => ['required', 'string', 'max:60'],
            'route' => ['required', Rule::enum(MedicineRoute::class)],
            'frequency' => ['required', Rule::enum(MedicineFrequency::class)],
            'times' => ['nullable', 'string', 'max:60'],
            'starts_at' => ['required', 'date'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'instructions' => ['nullable', 'string', 'max:500'],
            'employee_id' => ['required', 'integer'],
        ];
    }

    /** @param  array<string, mixed>  $fields  rules() keys; times as "08:00, 20:00"; starts_at in Pakistan time */
    public static function write(Admission $admission, array $fields, User $user): MedicationOrder
    {
        if (! $admission->isOpen()) {
            throw ValidationException::withMessages(['order' => 'The patient has left: no new orders.']);
        }

        $data = validator($fields, self::rules(), ['employee_id.required' => 'Choose the doctor who ordered it.', 'dose.required' => 'Write the dose (1 g, 500 mg, 10 ml).'])->validate();
        $product = empty($data['product_id']) ? null : Product::withoutGlobalScopes()->where('shop_id', $admission->shop_id)->find((int) $data['product_id']);
        $medicine = trim((string) ($product?->name ?? $data['medicine'] ?? ''));

        if ($medicine === '') {
            throw ValidationException::withMessages(['medicine' => 'Choose or type the medicine.']);
        }

        if (Doctors::forEmployee($admission->shop_id, (int) $data['employee_id']) === null) {
            throw ValidationException::withMessages(['employee_id' => 'Choose the doctor who ordered it.']);
        }

        $frequency = MedicineFrequency::from($data['frequency']);
        $times = self::times($frequency, $data['times'] ?? null);
        $starts = Carbon::parse($data['starts_at'], DoseSchedule::TIMEZONE)->utc();

        if ($starts->lessThan($admission->admitted_at->copy()->subMinute())) {
            throw ValidationException::withMessages(['starts_at' => 'An order starts after the admission.']);
        }

        $order = new MedicationOrder([
            'admission_id' => $admission->id,
            'patient_id' => $admission->patient_id,
            'product_id' => $product?->id,
            'medicine' => mb_substr($medicine, 0, 150),
            'dose' => trim($data['dose']),
            'route' => $data['route'],
            'frequency' => $frequency,
            'times' => $times,
            'starts_at' => $starts,
            'ends_at' => empty($data['days']) || $frequency === MedicineFrequency::Now ? null : $starts->copy()->addDays((int) $data['days']),
            'instructions' => trim((string) ($data['instructions'] ?? '')) ?: null,
            'employee_id' => (int) $data['employee_id'],
            'user_id' => $user->id,
        ]);
        $order->shop_id = $admission->shop_id;
        $order->save();

        AuditTrail::record($order, AccessAction::Created, null, $user);

        return $order;
    }

    /** Stops an order from now (or $at): no more doses fall due. */
    public static function stop(MedicationOrder $order, ?string $reason, User $user, ?CarbonInterface $at = null): MedicationOrder
    {
        return DB::transaction(function () use ($order, $reason, $user, $at) {
            $order = MedicationOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);

            if ($order->isStopped()) {
                throw ValidationException::withMessages(['order' => 'This order is already stopped.']);
            }

            $stoppedAt = $at ? Carbon::instance($at)->max($order->starts_at) : now();
            $order->forceFill(['stopped_at' => $stoppedAt, 'stopped_by' => $user->id, 'stop_reason' => mb_substr(trim((string) $reason), 0, 150) ?: null])->save();
            AuditTrail::record($order, AccessAction::Updated, 'Stopped', $user);

            return $order;
        });
    }

    /** Discharge stops whatever is still running, so nothing stays due on an empty bed. */
    public static function stopAll(Admission $admission, User $user, ?CarbonInterface $at = null): void
    {
        MedicationOrder::withoutGlobalScopes()->where('admission_id', $admission->id)->active()->get()
            ->each(fn (MedicationOrder $order) => self::stop($order, 'Patient left', $user, $at));
    }

    /** @return list<string>|null the times to keep on the order: null means the frequency's usual ones */
    protected static function times(MedicineFrequency $frequency, ?string $typed): ?array
    {
        $needed = DoseSchedule::timesNeeded($frequency);

        if ($needed === null || trim((string) $typed) === '') {
            return null;
        }

        $times = DoseSchedule::normalize($typed);

        if ($times === null || count($times) !== $needed) {
            throw ValidationException::withMessages(['times' => $frequency->label().' needs '.$needed.' '.str('time')->plural($needed).' a day, like '
                .implode(', ', DoseSchedule::defaultTimes($frequency)).'.']);
        }

        return $times === DoseSchedule::defaultTimes($frequency) ? null : $times;
    }
}
