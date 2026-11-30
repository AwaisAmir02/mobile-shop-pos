<?php

namespace App\Actions;

use App\Enums\FoodOrderType;
use App\Enums\StoreOrderStatus;
use App\Models\FoodOrder;
use App\Models\MenuItem;
use App\Models\Sale;
use App\Models\StoreConnection;
use App\Models\StoreMenuMapping;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Platforms\DeliveryPlatforms;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Delivery-platform orders into the kitchen (Food group P2). They arrive
 * through the one store-order inbox (StoreConnection + StoreOrders::receive,
 * a signed webhook), never a second one. On a food shop's connection with
 * to_kitchen on, they don't become a sale on acceptance:
 *
 *  1. received: the platform's items are matched to menu items by their code
 *     (store_menu_mappings), and the order must be decided by accept_by
 *     (accept_minutes from now). Auto-accept is a per-connection setting.
 *  2. accept: a delivery food order with the platform's prices, sent to the
 *     kitchen at once (tickets, the kitchen display, the print agent).
 *  3. picked up: billed as one share, as that platform's sale
 *     (StoreDriver::saleSource, the Daraz pattern). A marketplace holds the
 *     money until its payout (Shipments::recordMarketplace, then
 *     CourierSettlements); the shop's own website's cash-on-delivery order
 *     goes out with the shop's riders, a prepaid one is paid into the
 *     connection's account.
 *
 * Every step tells the platform through DeliveryPlatforms::push, which does
 * nothing for a platform we have no partnership with yet.
 */
class PlatformOrders
{
    /** Called by StoreOrders::receive for a to-kitchen connection. */
    public static function received(StoreOrder $order, StoreConnection $connection): StoreOrder
    {
        if ($order->accept_by === null) {
            $order->forceFill(['accept_by' => now()->addMinutes(max(1, (int) $connection->accept_minutes))])->save();
        }

        $mapped = StoreMenuMapping::withoutGlobalScopes()->where('store_connection_id', $connection->id)->pluck('menu_item_id', 'external_sku');

        foreach ($order->items()->whereNull('menu_item_id')->get() as $item) {
            if (filled($item->external_sku) && isset($mapped[$item->external_sku])) {
                $item->update(['menu_item_id' => $mapped[$item->external_sku]]);
            }
        }

        if ($connection->auto_accept && $order->isDecidable() && $order->items()->whereNull('menu_item_id')->doesntExist()) {
            // The order is already safely stored; if it can't go in by itself (an item finished), a person decides.
            try {
                self::accept($order, null);
            } catch (ValidationException $e) {
                report($e);
            }
        }

        return $order->fresh();
    }

    /** A line matched by hand, remembered for the platform's next orders. */
    public static function mapItem(StoreOrderItem $item, int $menuItemId): void
    {
        $order = $item->order;
        $menuItem = MenuItem::withoutGlobalScopes()->where('shop_id', $order->shop_id)->where('is_active', true)->find($menuItemId)
            ?? throw ValidationException::withMessages(['lines' => 'Choose an item on your menu.']);

        if (! $order->isDecidable()) {
            throw ValidationException::withMessages(['lines' => 'This order is already decided.']);
        }

        $item->update(['menu_item_id' => $menuItem->id]);

        if (filled($item->external_sku)) {
            StoreMenuMapping::updateOrCreate(['store_connection_id' => $order->store_connection_id, 'external_sku' => $item->external_sku], ['shop_id' => $order->shop_id, 'menu_item_id' => $menuItem->id]);
        }
    }

    public static function accept(StoreOrder $order, ?int $userId): FoodOrder
    {
        return DB::transaction(function () use ($order, $userId) {
            $order = StoreOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $connection = StoreConnection::withoutGlobalScopes()->findOrFail($order->store_connection_id);

            if (! $order->isDecidable()) {
                throw ValidationException::withMessages(['order' => 'This order is already '.mb_strtolower($order->status->label()).'.']);
            }

            if (! $order->to_kitchen || ! $connection->featureOn()) {
                throw ValidationException::withMessages(['order' => $connection->sendsToKitchen()
                    ? 'Delivery platform orders aren\'t on for this shop.'
                    : 'Online store isn\'t enabled for this shop, so this order can\'t be accepted.']);
            }

            // The shop's own website (not a delivery app): its lines name menu items and add-ons, priced by the menu.
            $ownWebsite = ! $connection->sendsToKitchen();
            $takeaway = $ownWebsite && $order->order_type === FoodOrderType::Takeaway->value;

            $items = $order->items()->where('removed', false)->orderBy('id')->get();

            if (($unmatched = $items->firstWhere('menu_item_id', null)) !== null) {
                throw ValidationException::withMessages(['lines' => "Choose the menu item for \"{$unmatched->product_name}\"."]);
            }

            $phone = (string) $order->customer_phone;
            $food = FoodOrders::open($connection->shop, [
                'order_type' => ($takeaway ? FoodOrderType::Takeaway : FoodOrderType::Delivery)->value,
                'customer_id' => $order->customer_id,
                'note' => mb_substr($connection->driver->label().' order '.$order->external_order_id.($takeaway ? ' · '.$order->customer_name.' '.$order->customer_phone : '').($order->note ? ' · '.$order->note : ''), 0, 255),
                'delivery_name' => $takeaway ? null : $order->customer_name,
                'delivery_phone' => ! $takeaway && PhoneNumber::isPakistaniMobile($phone) ? $phone : null,
                'delivery_address' => $takeaway ? null : $order->delivery_address,
                // A marketplace keeps its delivery fee; the shop's own website charges its own.
                'delivery_charge' => $connection->driver->isMarketplace() ? 0 : (float) $order->shipping_amount,
                'store_order_id' => $order->id,
            ], $userId);

            foreach ($items as $item) {
                if ($ownWebsite) {
                    // The website's add-on choices, checked and priced as staff's would be.
                    FoodOrders::addMenuItem($food, (int) $item->menu_item_id, (int) $item->quantity, $item->option_ids ?? []);

                    continue;
                }

                $name = MenuItem::withoutGlobalScopes()->whereKey($item->menu_item_id)->value('name');
                // The platform's own name for it (with any choices made there) goes to the kitchen as the note.
                FoodOrders::addMenuItem($food, (int) $item->menu_item_id, (int) $item->quantity, [], $item->product_name !== $name ? $item->product_name : null, (float) $item->unit_price);
            }

            FoodOrders::send($food->fresh());
            $order->update(['status' => StoreOrderStatus::Accepted, 'food_order_id' => $food->id, 'decided_by' => $userId, 'decided_at' => now()]);
            DeliveryPlatforms::push($order, 'accepted');

            return $food;
        });
    }

    public static function reject(StoreOrder $order, string $reason, int $userId): StoreOrder
    {
        $order = StoreOrders::reject($order, $reason, $userId);
        // Channel API v1 already heard "order.rejected" from StoreOrders; a platform hears it here.
        $order->forceFill(['platform_status' => 'rejected'])->save();

        return $order;
    }

    public static function prepared(StoreOrder $order): void
    {
        self::assertInKitchen($order);
        DeliveryPlatforms::push($order, 'prepared');
    }

    /** The platform's rider (or the shop's, for its own website) takes it: billed now, as one share. */
    public static function pickedUp(StoreOrder $order, ?int $userId): Sale
    {
        self::assertInKitchen($order);

        return DB::transaction(function () use ($order, $userId) {
            $connection = StoreConnection::withoutGlobalScopes()->findOrFail($order->store_connection_id);
            $food = FoodOrder::withoutGlobalScopes()->findOrFail($order->food_order_id);
            $prepaid = ! $connection->driver->isMarketplace() && $order->isPrepaid();
            // An own-website takeaway is paid in cash at the counter when it's collected.
            $collected = ! $prepaid && ! $connection->sendsToKitchen() && $order->order_type === FoodOrderType::Takeaway->value;
            $quantities = $food->items()->whereNull('sale_id')->get()->filter(fn ($line) => $line->status->isBillable())->mapWithKeys(fn ($line) => [$line->id => $line->quantity])->all();

            [$sale] = FoodOrders::bill($food, [[
                'quantities' => $quantities,
                'discount' => (float) $order->discount_amount,
                'payment_method' => $prepaid ? ($connection->shop_account_id ? 'account' : 'cash') : ($collected ? 'cash' : null),
                'shop_account_id' => $prepaid ? $connection->shop_account_id : null,
                'amount_paid' => $prepaid ? (float) $order->amount_paid : null,
            ]], $userId, $connection->driver->saleSource());

            $order->update(['sale_id' => $sale->id]);

            if ($connection->driver->isMarketplace()) {
                Shipments::recordMarketplace($sale, $order, $userId);
            }

            DeliveryPlatforms::push($order, 'picked_up');

            return $sale;
        });
    }

    /** Orders waiting, overdue first, for the screen's countdown. */
    public static function secondsLeft(StoreOrder $order): ?int
    {
        return $order->accept_by === null || ! $order->isDecidable() ? null : (int) now()->diffInSeconds($order->accept_by, false);
    }

    protected static function assertInKitchen(StoreOrder $order): void
    {
        if ($order->status !== StoreOrderStatus::Accepted || $order->food_order_id === null || $order->sale_id !== null) {
            throw ValidationException::withMessages(['order' => 'This order isn\'t in the kitchen.']);
        }
    }
}
