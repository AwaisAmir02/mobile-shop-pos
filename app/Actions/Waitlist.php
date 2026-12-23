<?php

namespace App\Actions;

use App\Enums\WaitlistStatus;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\WaitlistEntry;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\BookingSettings;
use App\Support\BookingSlots;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The waitlist for a full time on the booking page. People join in order.
 * When a booking for that time is cancelled (or moved away), the first person
 * waiting is offered the place: it is held for them for the shop's hold time
 * (BookingSettings::holdMinutes), and they are told on WhatsApp through the
 * shop's own number with a link to book it. If they don't book in time the
 * offer passes to the next (bookings:waitlist, every few minutes).
 *
 * A message that can't go (WhatsApp Messaging off, no approved template yet)
 * leaves the offer standing with the reason on it, so staff can send it by
 * hand from the Waitlist screen, as with every other reminder.
 */
class Waitlist
{
    public static function join(Shop $shop, int $serviceId, string $date, string $time, ?int $employeeId, ?string $name, ?string $phone): WaitlistEntry
    {
        $who = OnlineBookings::contact($name, $phone);
        $service = OnlineBookings::service($shop, $serviceId);
        $slot = BookingSlots::find($shop, $service, OnlineBookings::day($date), $time, $employeeId);

        if ($slot === null) {
            throw ValidationException::withMessages(['time' => 'Choose one of the times shown.']);
        }

        if ($slot['open']) {
            throw ValidationException::withMessages(['time' => 'That time is free now: book it instead.']);
        }

        $existing = WaitlistEntry::withoutGlobalScopes()->where('shop_id', $shop->id)->where('service_item_id', $service->id)->where('starts_at', $slot['starts_at'])
            ->where('phone', $who['phone'])->whereIn('status', WaitlistStatus::activeValues())->first();

        if ($existing !== null) {
            return $existing;
        }

        $entry = new WaitlistEntry([
            'service_item_id' => $service->id,
            'employee_id' => $service->isClass() ? null : $employeeId,
            'starts_at' => $slot['starts_at'],
            'name' => $who['name'],
            'phone' => $who['phone'],
        ]);
        $entry->shop_id = $shop->id;
        $entry->token = Str::random(32);
        $entry->save();

        return $entry;
    }

    /**
     * A booking gave up its time (cancelled, or moved to another): its place goes
     * to the next person waiting for that time, for each service it had.
     */
    public static function released(Appointment $appointment, ?CarbonInterface $startsAt = null, ?int $employeeId = null): void
    {
        $startsAt ??= $appointment->starts_at;

        if ($startsAt === null || $startsAt->isPast()) {
            return;
        }

        $appointment->loadMissing('services');

        foreach ($appointment->services->pluck('service_item_id')->filter()->unique() as $serviceId) {
            self::offerNext($appointment->shop_id, (int) $serviceId, CarbonImmutable::parse($startsAt)->utc());
        }
    }

    /** Offers the place to the first person waiting for this time who can take it now. Returns who was offered. */
    public static function offerNext(int $shopId, int $serviceId, CarbonImmutable $startsAt): ?WaitlistEntry
    {
        if ($startsAt->isPast()) {
            return null;
        }

        $offered = DB::transaction(function () use ($shopId, $serviceId, $startsAt) {
            $shop = Shop::whereKey($shopId)->lockForUpdate()->first();

            if ($shop === null) {
                return null;
            }

            $settings = BookingSettings::for($shop);
            $waiting = WaitlistEntry::withoutGlobalScopes()->with('serviceItem')->where('shop_id', $shopId)->where('service_item_id', $serviceId)
                ->where('starts_at', $startsAt)->where('status', WaitlistStatus::Waiting->value)->orderBy('id')->lockForUpdate()->get();

            foreach ($waiting as $entry) {
                $service = $entry->serviceItem;
                $slot = $service ? BookingSlots::find($shop, $service, $startsAt->setTimezone(BookingSettings::TIMEZONE)->startOfDay(),
                    $startsAt->setTimezone(BookingSettings::TIMEZONE)->format('H:i'), $entry->employee_id, $entry) : null;

                if ($slot === null || ! $slot['open']) {
                    continue;
                }

                $hold = now()->addMinutes($settings->holdMinutes);
                $entry->update([
                    'status' => WaitlistStatus::Offered,
                    'employee_id' => $service->isClass() ? null : ($entry->employee_id ?? $slot['free_staff'][0] ?? null),
                    'offered_at' => now(),
                    'offer_expires_at' => $hold->lessThan($startsAt) ? $hold : $startsAt->toMutable(),
                    'notify_error' => null,
                ]);

                return $entry;
            }

            return null;
        });

        if ($offered !== null) {
            self::notify($offered);
        }

        return $offered;
    }

    /** Tells them on WhatsApp; a failure is kept on the entry for staff to send by hand. */
    public static function notify(WaitlistEntry $entry): void
    {
        try {
            app(CustomerNotifications::class)->waitlistOpening($entry);
        } catch (Throwable $e) {
            $entry->forceFill(['notify_error' => mb_substr($e->getMessage(), 0, 255)])->save();
        }
    }

    /**
     * Offers that ran out pass on to the next person; entries for times already
     * started are closed.
     *
     * @return array{expired: int, offered: int}
     */
    public static function expireDue(): array
    {
        $expired = 0;
        $offered = 0;

        $lapsed = WaitlistEntry::withoutGlobalScopes()->where('status', WaitlistStatus::Offered->value)->where('offer_expires_at', '<=', now())->orderBy('id')->limit(500)->get();

        foreach ($lapsed as $entry) {
            $entry->update(['status' => WaitlistStatus::Expired]);
            $expired++;
            $offered += self::offerNext($entry->shop_id, $entry->service_item_id, CarbonImmutable::parse($entry->starts_at)->utc()) !== null ? 1 : 0;
        }

        $expired += WaitlistEntry::withoutGlobalScopes()->whereIn('status', WaitlistStatus::activeValues())->where('starts_at', '<=', now())
            ->update(['status' => WaitlistStatus::Expired->value, 'updated_at' => now()]);

        return ['expired' => $expired, 'offered' => $offered];
    }

    /** Off the list (they asked, or staff took them off). An offer they held goes to the next person. */
    public static function remove(WaitlistEntry $entry): void
    {
        if (! $entry->status->isActive()) {
            return;
        }

        $held = $entry->status === WaitlistStatus::Offered;
        $entry->update(['status' => WaitlistStatus::Removed]);

        if ($held) {
            self::offerNext($entry->shop_id, $entry->service_item_id, CarbonImmutable::parse($entry->starts_at)->utc());
        }
    }

    public static function link(WaitlistEntry $entry): string
    {
        $shop = Shop::findOrFail($entry->shop_id);

        return route('booking.waitlist', [BookingSettings::token($shop), $entry->token]);
    }

    /** "Sat 29 Nov at 4:00 PM", in shop time. */
    public static function when(WaitlistEntry $entry): string
    {
        return $entry->starts_at->copy()->timezone(BookingSettings::TIMEZONE)->format('D d M \a\t g:i A');
    }

    /** The message to send by hand (a wa.me link) when WhatsApp couldn't. */
    public static function messageText(WaitlistEntry $entry, string $shopName): string
    {
        return 'Assalam o Alaikum '.$entry->name.', a place has opened at '.$shopName.' for '.$entry->serviceItem?->name.' on '.self::when($entry)
            .'. It is held for you until '.$entry->offer_expires_at?->copy()->timezone(BookingSettings::TIMEZONE)->format('g:i A').'. Book it here: '.self::link($entry);
    }
}
