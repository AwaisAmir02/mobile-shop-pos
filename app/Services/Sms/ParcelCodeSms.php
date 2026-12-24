<?php

namespace App\Services\Sms;

use App\Enums\NotificationStatus;
use App\Enums\NotificationType;
use App\Models\Consignment;
use App\Models\CustomerNotification;
use App\Models\Shop;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\PhoneNumber;
use RuntimeException;

/**
 * A parcel's delivery code by SMS (Courier group), for when WhatsApp can't
 * send it: the courier has no WhatsApp connected, or the receiver isn't on
 * it. Sent from the platform's Plivo account like SMS payment reminders, so
 * it is off unless SMS is switched on (config reminders.sms) and counts
 * against the same monthly cap per shop. Kept to one plain SMS.
 */
class ParcelCodeSms
{
    public function __construct(protected PlivoSms $sms, protected CustomerNotifications $notifications) {}

    public function available(int $shopId): bool
    {
        return $this->notifications->smsRemindersAvailable()
            && $this->notifications->smsSentThisMonth($shopId) < (int) config('reminders.sms.monthly_cap_per_shop');
    }

    public function send(Consignment $parcel): CustomerNotification
    {
        if (! $this->available($parcel->shop_id)) {
            throw new RuntimeException('SMS is off, or this month\'s SMS are used up.');
        }

        if (! PhoneNumber::isPakistaniMobile($parcel->receiver_phone)) {
            throw new RuntimeException('The receiver has no Pakistani mobile number.');
        }

        $notification = new CustomerNotification([
            'shop_id' => $parcel->shop_id,
            'type' => NotificationType::ParcelUpdate,
            'notifiable_type' => $parcel->getMorphClass(),
            'notifiable_id' => $parcel->id,
            'delivery_mode' => 'sms',
            'body' => self::text(Shop::findOrFail($parcel->shop_id)->invoiceDisplayName(), $parcel->tracking_number, (string) $parcel->delivery_code),
        ]);

        try {
            $notification->wamid = $this->sms->send((string) $parcel->receiver_phone, $notification->body) ?: null;
            $notification->status = NotificationStatus::Sent;
            $notification->sent_at = now();
        } catch (RuntimeException $e) {
            $notification->status = NotificationStatus::Failed;
            $notification->error = mb_substr($e->getMessage(), 0, 500);
        }

        $notification->save();

        return $notification;
    }

    /** Plain characters only, so it stays one SMS. */
    public static function text(string $shop, string $tracking, string $code): string
    {
        $clean = fn (string $s) => trim(preg_replace('/[^A-Za-z0-9 .,&\-]/', '', $s) ?? '');

        return mb_strimwidth($clean($shop), 0, 30, '').': your parcel '.$clean($tracking).' is on its way. Code '.$code
            .'. Give it to the rider only when you have the parcel.';
    }
}
