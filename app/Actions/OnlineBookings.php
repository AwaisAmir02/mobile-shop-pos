<?php

namespace App\Actions;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ServiceTradeTool;
use App\Enums\WaitlistStatus;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\ServiceItem;
use App\Models\Shop;
use App\Models\WaitlistEntry;
use App\Support\BookingSettings;
use App\Support\BookingSlots;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A customer booking themselves on the shop's public page. The booking is an
 * ordinary appointment (Appointments::book, source online), so it shows on the
 * day calendar, is reminded, billed and reported like any other; nothing here
 * is a second booking system.
 *
 * The customer is matched to the shop's customer with the same mobile number,
 * or added as a new one. Bookings for a shop are taken one at a time (the
 * shop row is locked), so two people can't take the last place together.
 */
class OnlineBookings
{
    /** Whether the shop's booking page is open to the public. */
    public static function isOpen(?Shop $shop): bool
    {
        return $shop !== null && $shop->online_booking_enabled && ! $shop->isClosed() && $shop->usesTool(ServiceTradeTool::OnlineBooking)
            && $shop->usesTool(ServiceTradeTool::Appointments);
    }

    public static function service(Shop $shop, int $serviceId): ServiceItem
    {
        return ServiceItem::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->where('bookable_online', true)->find($serviceId)
            ?? throw ValidationException::withMessages(['service' => 'Choose one of the services listed.']);
    }

    public static function day(string $date): CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $date, BookingSettings::TIMEZONE)->startOfDay();
        } catch (Throwable) {
            throw ValidationException::withMessages(['date' => 'Choose a day.']);
        }
    }

    /**
     * @return array{name: string, phone: string}
     */
    public static function contact(?string $name, ?string $phone): array
    {
        $name = trim((string) $name);

        if (mb_strlen($name) < 2) {
            throw ValidationException::withMessages(['name' => 'Enter your name.']);
        }

        if (! PhoneNumber::isPakistaniMobile($phone)) {
            throw ValidationException::withMessages(['phone' => 'Enter your mobile number, e.g. 0300 1234567.']);
        }

        return ['name' => mb_substr($name, 0, 100), 'phone' => '0'.substr((string) PhoneNumber::normalize($phone), 2)];
    }

    public static function book(Shop $shop, int $serviceId, string $date, string $time, ?int $employeeId, ?string $name, ?string $phone, ?WaitlistEntry $offer = null): Appointment
    {
        $who = self::contact($name, $phone);
        $service = self::service($shop, $serviceId);
        $day = self::day($date);

        return DB::transaction(function () use ($shop, $service, $day, $time, $employeeId, $who, $offer) {
            Shop::whereKey($shop->id)->lockForUpdate()->first();

            if ($offer !== null) {
                $offer = WaitlistEntry::withoutGlobalScopes()->whereKey($offer->id)->lockForUpdate()->firstOrFail();

                if (! $offer->holdsPlace()) {
                    throw ValidationException::withMessages(['time' => 'This offer has ended. Join the waitlist again or choose another time.']);
                }

                $employeeId = $offer->employee_id;
            }

            $slot = BookingSlots::find($shop, $service, $day, $time, $employeeId, $offer);

            if ($slot === null || ! $slot['open']) {
                throw ValidationException::withMessages(['time' => 'That time has just been taken. Choose another, or join the waitlist for it.']);
            }

            $customer = self::customer($shop, $who['name'], $who['phone']);
            $staffId = $service->isClass() ? null : ($slot['free_staff'][0] ?? null);

            $appointment = Appointments::book([
                'customer_id' => $customer->id,
                'employee_id' => $staffId,
                'date' => $day->toDateString(),
                'time' => $time,
                'notes' => 'Booked online',
            ], [['service_item_id' => $service->id]], $shop->id, null);

            $appointment->forceFill(['source' => AppointmentSource::Online, 'public_token' => Str::random(32)])->save();

            // Whoever was waiting for this time with the same number is now booked into it.
            WaitlistEntry::withoutGlobalScopes()->where('shop_id', $shop->id)->where('service_item_id', $service->id)
                ->where('starts_at', $slot['starts_at'])->where('phone', $who['phone'])->whereIn('status', WaitlistStatus::activeValues())
                ->update(['status' => WaitlistStatus::Booked->value, 'appointment_id' => $appointment->id, 'updated_at' => now()]);

            return $appointment;
        });
    }

    /** The customer cancels from their booking's own link, any time before it starts. */
    public static function cancelByCustomer(Appointment $appointment): Appointment
    {
        if ($appointment->status !== AppointmentStatus::Booked || $appointment->starts_at === null || $appointment->starts_at->isPast()) {
            throw ValidationException::withMessages(['appointment' => 'This booking can\'t be cancelled here any more. Please call the shop.']);
        }

        return Appointments::move($appointment, AppointmentStatus::Cancelled);
    }

    /** The shop's customer with this mobile number, however it was typed in, or a new one. */
    public static function customer(Shop $shop, string $name, string $localPhone): Customer
    {
        $international = '92'.substr($localPhone, 1);
        $variants = [$localPhone, $international, '+'.$international, substr($localPhone, 0, 4).' '.substr($localPhone, 4), substr($localPhone, 0, 4).'-'.substr($localPhone, 4)];

        $existing = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('phone', $variants)->orderBy('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        $customer = new Customer(['name' => $name, 'phone' => $localPhone]);
        $customer->shop_id = $shop->id;
        $customer->save();

        return $customer;
    }

    public static function manageUrl(Shop $shop, Appointment $appointment): string
    {
        return route('booking.appointment', [BookingSettings::token($shop), $appointment->public_token]);
    }
}
