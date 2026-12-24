<?php

namespace App\Support;

use App\Actions\Leaves;
use App\Enums\AppointmentStatus;
use App\Enums\WaitlistStatus;
use App\Models\Appointment;
use App\Models\Employee;
use App\Models\ServiceItem;
use App\Models\Shop;
use App\Models\WaitlistEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The times a service can be booked on one day, as the public booking page
 * shows them: open, or full (and so open to the waitlist).
 *
 * - A staff service (capacity 1) runs on the shop's slot grid inside its
 *   opening hours. A time is open while at least one bookable staff member
 *   (takes_appointments) has nothing else booked across it: the same rule
 *   Appointments::assertFree applies at the desk.
 * - A class (capacity over 1) runs only at its own class times, and is open
 *   while fewer than its capacity are booked at that start.
 *
 * A place offered to someone on the waitlist counts as taken until their
 * offer runs out, except for that person ($for).
 */
class BookingSlots
{
    /**
     * @return list<array{time: string, starts_at: CarbonImmutable, open: bool, places: ?int, free_staff: list<int>}>
     */
    public static function forDay(Shop $shop, ServiceItem $service, CarbonImmutable $day, ?int $employeeId = null, ?WaitlistEntry $for = null): array
    {
        $settings = BookingSettings::for($shop);
        $day = $day->setTimezone(BookingSettings::TIMEZONE)->startOfDay();
        $today = CarbonImmutable::now(BookingSettings::TIMEZONE)->startOfDay();

        if ($day->lt($today) || $day->gt($settings->lastDay())) {
            return [];
        }

        $starts = self::starts($settings, $service, $day);
        $earliest = $for !== null ? CarbonImmutable::now(BookingSettings::TIMEZONE) : $settings->earliest();
        $starts = array_values(array_filter($starts, fn (CarbonImmutable $start) => $start->gte($earliest)));

        if ($starts === []) {
            return [];
        }

        [$appointments, $holds] = self::booked($shop->id, $day, $for);
        // Staff on approved leave that day aren't bookable.
        $away = Leaves::onLeave($shop->id, $day->toDateString())->keys()->all();
        $staff = $service->isClass() ? [] : array_values(array_diff(self::staff($shop->id, $employeeId), $away));
        $slots = [];

        foreach ($starts as $start) {
            $utc = $start->utc();

            if ($service->isClass()) {
                $taken = $appointments->filter(fn (Appointment $a) => $a->starts_at->eq($utc) && $a->services->count() === 1 && $a->services->first()->service_item_id === $service->id)->count()
                    + $holds->filter(fn (WaitlistEntry $w) => $w->service_item_id === $service->id && $w->starts_at->eq($utc))->count();
                $places = max(0, $service->capacity - $taken);
                $slots[] = ['time' => $start->format('H:i'), 'starts_at' => $utc, 'open' => $places > 0, 'places' => $places, 'free_staff' => []];

                continue;
            }

            $end = $utc->addMinutes(max(5, (int) $service->duration_minutes));
            $free = array_values(array_filter($staff, fn (int $id) => ! self::busy($id, $utc, $end, $appointments, $holds)));
            $slots[] = ['time' => $start->format('H:i'), 'starts_at' => $utc, 'open' => $free !== [], 'places' => null, 'free_staff' => $free];
        }

        return $slots;
    }

    /** One time on a day, or null when the service doesn't run then. */
    public static function find(Shop $shop, ServiceItem $service, CarbonImmutable $day, string $time, ?int $employeeId = null, ?WaitlistEntry $for = null): ?array
    {
        return collect(self::forDay($shop, $service, $day, $employeeId, $for))->firstWhere('time', $time);
    }

    /** @return list<CarbonImmutable> in shop time */
    protected static function starts(BookingSettings $settings, ServiceItem $service, CarbonImmutable $day): array
    {
        if ($service->isClass()) {
            return array_map(fn (string $time) => $day->setTimeFromTimeString($time), $service->classTimesOn($day->isoWeekday()));
        }

        $hours = $settings->hoursOn($day);

        if ($hours === null) {
            return [];
        }

        $starts = [];
        $length = max(5, (int) $service->duration_minutes);

        for ($at = $hours['open']; $at->addMinutes($length)->lte($hours['close']); $at = $at->addMinutes($settings->slotMinutes)) {
            $starts[] = $at;
        }

        return $starts;
    }

    /** @return list<int> */
    protected static function staff(int $shopId, ?int $employeeId): array
    {
        return Employee::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->where('takes_appointments', true)
            ->when($employeeId, fn ($q) => $q->whereKey($employeeId))
            ->orderBy('name')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The day's open bookings (with a day either side for long ones) and the places held for the waitlist.
     *
     * @return array{0: Collection<int, Appointment>, 1: Collection<int, WaitlistEntry>}
     */
    protected static function booked(int $shopId, CarbonImmutable $day, ?WaitlistEntry $for): array
    {
        $from = $day->subDay()->utc();
        $to = $day->addDays(2)->utc();

        $appointments = Appointment::withoutGlobalScopes()->with('services')
            ->where('shop_id', $shopId)
            ->whereIn('status', AppointmentStatus::openValues())
            ->whereNotNull('starts_at')
            ->whereBetween('starts_at', [$from, $to])
            ->get();

        $holds = WaitlistEntry::withoutGlobalScopes()->with('serviceItem')
            ->where('shop_id', $shopId)
            ->where('status', WaitlistStatus::Offered->value)
            ->where('offer_expires_at', '>', now())
            ->whereBetween('starts_at', [$from, $to])
            ->when($for, fn ($q) => $q->whereKeyNot($for->id))
            ->get();

        return [$appointments, $holds];
    }

    protected static function busy(int $employeeId, CarbonImmutable $start, CarbonImmutable $end, Collection $appointments, Collection $holds): bool
    {
        $booked = $appointments->contains(fn (Appointment $a) => $a->employee_id === $employeeId && $a->starts_at->lt($end) && $a->endsAt()->gt($start));

        return $booked || $holds->contains(fn (WaitlistEntry $w) => $w->employee_id === $employeeId && $w->starts_at->lt($end)
            && $w->starts_at->copy()->addMinutes(max(5, (int) $w->serviceItem?->duration_minutes))->gt($start));
    }
}
