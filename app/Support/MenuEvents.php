<?php

namespace App\Support;

use App\Models\MenuItem;
use App\Models\StoreConnection;
use App\Models\StoreEvent;
use Illuminate\Support\Collection;

/**
 * Tells the shop's own website that its menu changed (docs/channel-api-v1.md,
 * "Your own website"), through the same signed events as stock. Only an own
 * website with a callback hears it: a delivery app's kitchen connection
 * doesn't, and a paused connection hears nothing until it resumes.
 *
 * menu.updated carries no menu: the website fetches GET /menu. One waiting
 * to be sent is enough, so a burst of edits sends one. An item running out
 * or coming back is its own event, menu_item.availability_changed.
 */
class MenuEvents
{
    public const UPDATED = 'menu.updated';

    public const AVAILABILITY = 'menu_item.availability_changed';

    /** An item, category, price, deal or add-on changed, or an item was hidden, shown or taken off. */
    public static function menuChanged(int $shopId): void
    {
        foreach (self::connections($shopId) as $connection) {
            $waiting = StoreEvent::withoutGlobalScopes()->where('store_connection_id', $connection->id)->where('type', self::UPDATED)->undelivered()->exists();

            if (! $waiting) {
                StoreEvents::record($connection, self::UPDATED);
            }
        }
    }

    /** Finished for today, or back on. Only for an item the website shows. */
    public static function availabilityChanged(MenuItem $item): void
    {
        if (! $item->is_active || $item->hidden_from_website) {
            return;
        }

        foreach (self::connections($item->shop_id) as $connection) {
            StoreEvents::record($connection, self::AVAILABILITY, ['menu_item_id' => $item->id, 'available' => (bool) $item->is_available]);
        }
    }

    /** @return Collection<int, StoreConnection> */
    protected static function connections(int $shopId): Collection
    {
        return StoreConnection::withoutGlobalScopes()
            ->where('shop_id', $shopId)
            ->ownWebsite()
            ->whereNotNull('callback_url')
            ->get()
            ->filter(fn (StoreConnection $connection) => $connection->isLive())
            ->values();
    }
}
