<?php

namespace App\Platforms;

use App\Enums\StoreDriver;
use App\Models\StoreOrder;
use App\Support\StoreEvents;

/**
 * Telling a delivery platform what happened to its order (Food group P2):
 * accepted, rejected, prepared, picked up. One place every platform goes
 * through, so a real one plugs in here and nowhere else.
 *
 * - Own website (Channel API v1): the existing signed events to the shop's
 *   callback (StoreEvents), the same ones a non-food store order sends.
 * - foodpanda: nothing is sent. It needs a Delivery Hero POS partnership and
 *   the credentials it issues; until then the status is only kept on the
 *   order (store_orders.platform_status), and the shop also updates the
 *   platform's own tablet as it does today.
 */
final class DeliveryPlatforms
{
    public const STATUSES = ['accepted', 'rejected', 'prepared', 'picked_up'];

    public static function push(StoreOrder $order, string $status, array $data = []): void
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown platform status \"{$status}\".");
        }

        $order->forceFill(['platform_status' => $status])->save();

        match (\App\Models\StoreConnection::withoutGlobalScopes()->find($order->store_connection_id)?->driver) {
            StoreDriver::Api => StoreEvents::forOrder($order, 'order.'.$status, $data),
            // Awaiting partnership: no API to call yet.
            default => null,
        };
    }
}
