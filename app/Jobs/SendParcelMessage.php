<?php

namespace App\Jobs;

use App\Enums\ConsignmentStatus;
use App\Enums\CourierTool;
use App\Enums\NotificationStatus;
use App\Enums\ParcelUpdate;
use App\Models\Consignment;
use App\Models\CourierSetting;
use App\Models\Shop;
use App\Services\Sms\ParcelCodeSms;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * WhatsApp to a parcel's receiver or its shipper after it moved (Courier
 * group), from the courier's own number: the code some shippers want asked
 * for at the door, and the updates the courier switched on (ParcelUpdate). Queued, so handing a rider forty parcels doesn't
 * wait for forty messages. Quiet when it can't go: the parcel has moved
 * either way, and the messages log says what failed.
 */
class SendParcelMessage implements ShouldQueue
{
    use Queueable;

    /** Worked after everything else (routes/console.php): a courier's morning is thousands of these, and other shops' work shouldn't wait for them. */
    public const QUEUE = 'parcels';

    public function __construct(public int $parcelId, public string $status, public ?string $reason = null)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(): void
    {
        $parcel = Consignment::withoutGlobalScopes()->find($this->parcelId);

        // It moved again while this waited: that step sends its own.
        if ($parcel === null || $parcel->status->value !== $this->status) {
            return;
        }

        $coded = $parcel->status === ConsignmentStatus::OutForDelivery && $parcel->otp_required && $parcel->delivery_code !== null;

        if ($coded) {
            self::code($parcel);
        }

        if (! Shop::find($parcel->shop_id)?->usesTool(CourierTool::Tracking)) {
            return;
        }

        foreach (CourierSetting::of($parcel->shop_id)->parcelUpdates() as $update) {
            // The message with the code already says it is out.
            if ($update->status() === $parcel->status && ! ($coded && $update === ParcelUpdate::ReceiverOut)) {
                self::update($parcel, $update, $this->reason);
            }
        }
    }

    protected static function update(Consignment $parcel, ParcelUpdate $update, ?string $reason): void
    {
        $cash = $update === ParcelUpdate::ReceiverOut && (float) $parcel->cod_amount > 0;

        try {
            app(CustomerNotifications::class)->parcelUpdate($parcel, 'parcel_update.'.$update->value.($cash ? '_cash' : ''), [
                'receiver' => $parcel->receiver_name, 'city' => $parcel->city_name, 'name' => $parcel->received_by ?? $parcel->receiver_name,
                'reason' => (string) $reason, 'amount' => CustomerNotifications::money((float) $parcel->cod_amount),
            ], $update->toShipper());
        } catch (RuntimeException) {
            // No number, no connection, or no messages left on the plan: the parcel has moved either way.
        }
    }

    /** The code its receiver gives the rider: on WhatsApp, or by SMS where that fails and SMS is on. False when neither went. */
    public static function code(Consignment $parcel): bool
    {
        try {
            $sent = app(CustomerNotifications::class)->parcelUpdate($parcel, 'parcel_code', ['code' => $parcel->delivery_code])->status === NotificationStatus::Sent;
        } catch (RuntimeException) {
            $sent = false;
        }

        if (! $sent && app(ParcelCodeSms::class)->available($parcel->shop_id)) {
            try {
                $sent = app(ParcelCodeSms::class)->send($parcel)->status === NotificationStatus::Sent;
            } catch (RuntimeException) {
                $sent = false;
            }
        }

        if ($sent) {
            Consignment::withoutGlobalScopes()->whereKey($parcel->id)->update(['delivery_code_sent_at' => now()]);
        }

        return $sent;
    }
}
