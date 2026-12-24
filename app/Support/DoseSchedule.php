<?php

namespace App\Support;

use App\Enums\MedicineFrequency;
use App\Models\MedicationOrder;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * When an inpatient medicine order's doses are due. Each frequency has the
 * ward's usual clock times (BD at 9 and 9, TDS eight-hourly), which the
 * doctor may change; a weekly dose falls on the weekday the order started,
 * a stat dose once at the start, and a when-needed (SOS) dose has no times.
 * Times are Pakistan time; the slots come back in UTC, as stored.
 */
final class DoseSchedule
{
    public const TIMEZONE = 'Asia/Karachi';

    /** @return list<string> the usual "HH:MM" times for a frequency */
    public static function defaultTimes(MedicineFrequency $frequency): array
    {
        return match ($frequency) {
            MedicineFrequency::Once, MedicineFrequency::Weekly => ['09:00'],
            MedicineFrequency::Twice => ['09:00', '21:00'],
            MedicineFrequency::Thrice => ['06:00', '14:00', '22:00'],
            MedicineFrequency::FourTimes => ['00:00', '06:00', '12:00', '18:00'],
            MedicineFrequency::Bedtime => ['22:00'],
            MedicineFrequency::WhenNeeded, MedicineFrequency::Now => [],
        };
    }

    /** How many times a day a frequency needs, or null when it has no daily times. */
    public static function timesNeeded(MedicineFrequency $frequency): ?int
    {
        return match ($frequency) {
            MedicineFrequency::WhenNeeded, MedicineFrequency::Now => null,
            MedicineFrequency::Weekly => 1,
            default => (int) $frequency->perDay(),
        };
    }

    /**
     * The doctor's times, cleaned: "8:00" is "08:00", sorted, no repeats.
     *
     * @param  list<string>|string|null  $times
     * @return list<string>|null null when one isn't a clock time
     */
    public static function normalize(array|string|null $times): ?array
    {
        $times = is_string($times) ? preg_split('/[\s,]+/', trim($times), -1, PREG_SPLIT_NO_EMPTY) : ($times ?? []);
        $clean = [];

        foreach ($times as $time) {
            if (! preg_match('/^([01]?\d|2[0-3])[:.]([0-5]\d)$/', trim((string) $time), $m)) {
                return null;
            }

            $clean[] = str_pad($m[1], 2, '0', STR_PAD_LEFT).':'.$m[2];
        }

        $clean = array_values(array_unique($clean));
        sort($clean);

        return $clean;
    }

    /** @return list<string> the order's own times, or its frequency's usual ones */
    public static function timesFor(MedicationOrder $order): array
    {
        return $order->times ?: self::defaultTimes($order->frequency);
    }

    /**
     * The order's due times from $from to $to (both UTC), oldest first.
     *
     * @return Collection<int, Carbon>
     */
    public static function slots(MedicationOrder $order, CarbonInterface $from, CarbonInterface $to): Collection
    {
        $start = Carbon::instance($order->starts_at);
        $end = $order->endsBy() ? Carbon::instance($order->endsBy()) : null;
        $from = Carbon::instance($from)->max($start);
        $to = $end ? Carbon::instance($to)->min($end) : Carbon::instance($to);

        if ($order->frequency === MedicineFrequency::Now) {
            return $start->between($from, $to) ? collect([$start->copy()]) : collect();
        }

        $slots = collect();

        if ($from->greaterThan($to)) {
            return $slots;
        }

        $times = self::timesFor($order);
        $day = $from->copy()->timezone(self::TIMEZONE)->startOfDay();
        $last = $to->copy()->timezone(self::TIMEZONE)->startOfDay();
        $weekday = $start->copy()->timezone(self::TIMEZONE)->dayOfWeek;

        while ($day->lessThanOrEqualTo($last)) {
            if ($order->frequency !== MedicineFrequency::Weekly || $day->dayOfWeek === $weekday) {
                foreach ($times as $time) {
                    $slot = Carbon::parse($day->toDateString().' '.$time, self::TIMEZONE)->utc();

                    if ($slot->greaterThanOrEqualTo($from) && $slot->lessThanOrEqualTo($to)) {
                        $slots->push($slot);
                    }
                }
            }

            $day->addDay();
        }

        return $slots->sort()->values();
    }

    /** Whether $at is one of the order's due times. */
    public static function isSlot(MedicationOrder $order, CarbonInterface $at): bool
    {
        $at = Carbon::instance($at)->utc();

        return self::slots($order, $at->copy()->subMinute(), $at->copy()->addMinute())->contains(fn (Carbon $slot) => $slot->equalTo($at));
    }
}
