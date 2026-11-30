<?php

namespace App\Actions;

use App\Enums\FoodTool;
use App\Enums\ReservationStatus;
use App\Models\Shop;
use App\Models\TableReservation;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Support\Collection;

/**
 * WhatsApp reminders for table bookings (Food group P2), the ServiceReminders
 * pattern: a booking 1 to 24 hours away, with a customer, in a shop with
 * customer messages and reminders on and the Reservations tool, is marked
 * reminded first and then sent once. The message is the approved
 * appointment_reminder template; nothing new is submitted to Meta. Staff
 * can always send it by hand from Reservations.
 */
class ReservationReminders
{
    public static function sendDue(CustomerNotifications $notifications, int $limit = 200): int
    {
        $sent = 0;

        foreach (self::due($limit) as $reservation) {
            $reservation->forceFill(['reminded_at' => now()])->save();

            try {
                $notifications->reservationReminder($reservation);
                $sent++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $sent;
    }

    /** @return Collection<int, TableReservation> */
    public static function due(int $limit = 200): Collection
    {
        $shops = Shop::query()->where('whatsapp_messaging_enabled', true)->where('service_reminders_enabled', true)->whereNotNull('business_category')
            ->get(['id', 'business_category', 'business_addons'])->filter(fn (Shop $shop) => $shop->usesTool(FoodTool::Reservations))->pluck('id')->all();

        return TableReservation::withoutGlobalScopes()
            ->whereIn('shop_id', $shops)
            ->where('status', ReservationStatus::Booked->value)
            ->whereNotNull('customer_id')
            ->whereNull('reminded_at')
            ->whereBetween('starts_at', [now()->addHour(), now()->addDay()])
            ->orderBy('starts_at')->limit($limit)->get();
    }
}
