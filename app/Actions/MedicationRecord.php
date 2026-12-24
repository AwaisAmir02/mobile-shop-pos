<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\DoseStatus;
use App\Models\Admission;
use App\Models\MedicationDose;
use App\Models\MedicationOrder;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The medication administration record (MAR): each due dose of an order
 * marked given, held, refused or missed, by the nurse at the bedside, at
 * the time it happened. A scheduled time takes one standing entry; a
 * when-needed (SOS) dose is recorded whenever it's given. A wrong entry is
 * struck out (InpatientCharts::strikeOut) and recorded again.
 */
class MedicationRecord
{
    /** A dose not marked this long after it fell due shows as overdue. */
    public const OVERDUE_MINUTES = 60;

    /** How far ahead of its time a dose may be marked (given early, or held in advance for a scan). */
    public const EARLY_HOURS = 12;

    public static function record(MedicationOrder $order, ?CarbonInterface $dueAt, DoseStatus $status, ?string $note, User $user, ?CarbonInterface $at = null): MedicationDose
    {
        $at = $at ? Carbon::instance($at)->utc() : now();
        $note = trim((string) $note);

        if ($status->needsReason() && $note === '') {
            throw ValidationException::withMessages(['note' => 'Say why it wasn\'t given.']);
        }

        if ($at->greaterThan(now()->addMinutes(5))) {
            throw ValidationException::withMessages(['recorded_at' => 'A dose is recorded when it happens, not ahead.']);
        }

        return DB::transaction(function () use ($order, $dueAt, $status, $note, $user, $at) {
            $order = MedicationOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
            $admission = Admission::withoutGlobalScopes()->findOrFail($order->admission_id);

            if (! $admission->isOpen()) {
                throw ValidationException::withMessages(['dose' => 'The patient has left: the chart is closed.']);
            }

            if ($dueAt === null) {
                if (! $order->isWhenNeeded()) {
                    throw ValidationException::withMessages(['dose' => 'Pick the due time this dose is for.']);
                }

                if ($order->isStopped() || $at->lessThan($order->starts_at) || ($order->ends_at && $at->greaterThan($order->ends_at))) {
                    throw ValidationException::withMessages(['dose' => 'This order isn\'t running at that time.']);
                }
            } else {
                $dueAt = Carbon::instance($dueAt)->utc();

                if ($dueAt->greaterThan(now()->addHours(self::EARLY_HOURS))) {
                    throw ValidationException::withMessages(['dose' => 'That dose isn\'t due yet.']);
                }

                if (! DoseSchedule::isSlot($order, $dueAt)) {
                    throw ValidationException::withMessages(['dose' => 'That isn\'t one of this order\'s due times.']);
                }

                if (MedicationDose::withoutGlobalScopes()->standing()->where('medication_order_id', $order->id)->where('due_at', $dueAt)->exists()) {
                    throw ValidationException::withMessages(['dose' => 'This dose is already on the chart. Strike it out first to change it.']);
                }
            }

            $dose = new MedicationDose([
                'medication_order_id' => $order->id,
                'admission_id' => $order->admission_id,
                'patient_id' => $order->patient_id,
                'due_at' => $dueAt,
                'recorded_at' => $at,
                'status' => $status,
                'note' => $note === '' ? null : mb_substr($note, 0, 500),
                'user_id' => $user->id,
            ]);
            $dose->shop_id = $order->shop_id;
            $dose->save();

            AuditTrail::record($dose, AccessAction::Created, 'Dose '.strtolower($status->label()), $user);

            return $dose;
        });
    }

    /**
     * One admission's MAR for a day (Pakistan time): each order that runs
     * that day, its due times with what was recorded for each, and the
     * when-needed doses given.
     *
     * @param  Collection<int, MedicationOrder>  $orders  with their doses loaded
     * @return list<array{order: MedicationOrder, slots: list<array{due: Carbon, dose: ?MedicationDose, state: string}>, extra: Collection<int, MedicationDose>}>
     */
    public static function day(Collection $orders, string $date): array
    {
        $from = Carbon::parse($date, DoseSchedule::TIMEZONE)->startOfDay()->utc();
        $to = $from->copy()->addDay()->subSecond();
        $rows = [];

        foreach ($orders as $order) {
            $slots = DoseSchedule::slots($order, $from, $to);
            $doses = $order->doses->filter(fn (MedicationDose $d) => ! $d->isStruckOut());
            $extra = $order->doses->filter(fn (MedicationDose $d) => $d->due_at === null && $d->recorded_at->between($from, $to))->values();

            if ($slots->isEmpty() && $extra->isEmpty() && ! ($order->isWhenNeeded() && self::runsOn($order, $from, $to))) {
                continue;
            }

            $rows[] = [
                'order' => $order,
                'slots' => $slots->map(function (Carbon $due) use ($doses, $order) {
                    $dose = $doses->first(fn (MedicationDose $d) => $d->due_at?->equalTo($due));
                    $struck = $order->doses->filter(fn (MedicationDose $d) => $d->isStruckOut() && $d->due_at?->equalTo($due))->values();

                    return ['due' => $due, 'dose' => $dose, 'struck' => $struck, 'state' => self::state($due, $dose)];
                })->all(),
                'extra' => $extra,
            ];
        }

        return $rows;
    }

    /** due, overdue, upcoming, or the recorded status. */
    public static function state(CarbonInterface $due, ?MedicationDose $dose): string
    {
        if ($dose !== null) {
            return $dose->status->value;
        }

        if ($due->isFuture()) {
            return $due->lessThanOrEqualTo(now()->addMinutes(self::OVERDUE_MINUTES)) ? 'due' : 'upcoming';
        }

        return $due->lessThan(now()->subMinutes(self::OVERDUE_MINUTES)) ? 'overdue' : 'due';
    }

    /**
     * For the nursing station: how many doses are due now and overdue, per admission.
     *
     * @param  Collection<int, MedicationOrder>  $orders  active orders with their doses, of many admissions
     * @return array<int, array{due: int, overdue: int}>
     */
    public static function pending(Collection $orders): array
    {
        $from = now()->subDay();
        $to = now()->addMinutes(self::OVERDUE_MINUTES);
        $counts = [];

        foreach ($orders as $order) {
            $taken = $order->doses->filter(fn (MedicationDose $d) => ! $d->isStruckOut() && $d->due_at !== null)->map(fn ($d) => $d->due_at->getTimestamp())->all();

            foreach (DoseSchedule::slots($order, $from, $to) as $slot) {
                if (in_array($slot->getTimestamp(), $taken, true)) {
                    continue;
                }

                $state = self::state($slot, null);
                $counts[$order->admission_id] ??= ['due' => 0, 'overdue' => 0];

                if ($state === 'overdue') {
                    $counts[$order->admission_id]['overdue']++;
                } elseif ($state === 'due') {
                    $counts[$order->admission_id]['due']++;
                }
            }
        }

        return $counts;
    }

    protected static function runsOn(MedicationOrder $order, CarbonInterface $from, CarbonInterface $to): bool
    {
        return $order->starts_at->lessThanOrEqualTo($to) && ($order->endsBy() === null || $order->endsBy()->greaterThanOrEqualTo($from));
    }
}
