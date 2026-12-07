<?php

namespace App\Actions;

use App\Enums\FulfillmentStatus;
use App\Enums\LimitKey;
use App\Enums\SaleSource;
use App\Enums\StoreOrderStatus;
use App\Exceptions\UsageLimitReached;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StoreConnection;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Models\StoreProduct;
use App\Services\Billing\Entitlements;
use App\Support\StoreEvents;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An online store's orders. Nothing here consumes stock: accepting goes through
 * CreateSale like every other sale, so FIFO/FEFO, frozen costs, expiry refusals,
 * dues and the ledger all behave exactly as they do at the counter.
 */
class StoreOrders
{
    /**
     * The contract's order.created shape (docs/channel-api-v1.md), the one set of
     * rules for every way an order arrives: our API webhook, and Shopify and
     * WooCommerce orders once mapped into it (App\Storefronts).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function rules(array $data): array
    {
        return [
            'external_order_id' => ['required', 'string', 'max:100'],
            'placed_at' => ['required', 'date'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['nullable', 'string', 'max:120'],
            'customer.phone' => ['nullable', 'string', 'max:50', \Illuminate\Validation\Rule::requiredIf(fn () => ($data['payment']['method'] ?? null) === StoreOrder::COD)],
            'customer.address' => ['nullable', 'string', 'max:500'],
            'customer.area' => ['nullable', 'string', 'max:200'],
            'payment' => ['required', 'array'],
            'payment.method' => ['required', \Illuminate\Validation\Rule::in([StoreOrder::PREPAID, StoreOrder::COD])],
            'payment.amount_paid' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'shipping_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'note' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            // A food shop's own website sends menu lines instead (WebsiteOrders::check).
            'order_type' => ['nullable', \Illuminate\Validation\Rule::in(['delivery', 'takeaway'])],
            'items.*.product_id' => ['nullable', 'integer', 'min:1', 'required_without_all:items.*.external_sku,items.*.menu_item_id'],
            'items.*.external_sku' => ['nullable', 'string', 'max:100', 'required_without_all:items.*.product_id,items.*.menu_item_id'],
            'items.*.menu_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.option_ids' => ['nullable', 'array', 'max:30'],
            'items.*.option_ids.*' => ['integer', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
        ];
    }

    /**
     * The contract's rules, then a food shop's menu lines checked as staff
     * would check them (WebsiteOrders::check). The signed webhook and the
     * hosted order page both go through this.
     *
     * @param  array<string, mixed>  $data
     */
    public static function validator(StoreConnection $connection, array $data): \Illuminate\Validation\Validator
    {
        $validator = \Illuminate\Support\Facades\Validator::make($data, self::rules($data));
        $validator->after(fn (\Illuminate\Validation\Validator $validator) => WebsiteOrders::check($connection, $data, $validator));

        return $validator;
    }

    /**
     * Validates an order mapped from a platform's own payload against the contract
     * and stores it. Throws ValidationException when the mapping can't make a valid order.
     *
     * @param  array<string, mixed>  $data
     */
    public static function receiveMapped(StoreConnection $connection, array $data, string $eventId): StoreOrder
    {
        return self::receive($connection, \Illuminate\Support\Facades\Validator::make($data, self::rules($data))->validate(), $eventId);
    }

    /**
     * Stored whatever the plan's limit says: the customer has already bought, so an
     * order is never dropped. The limit is enforced when someone accepts it. Sending
     * the same order again changes nothing and returns the one already held.
     *
     * @param  array<string, mixed>  $data  validated, in the shape of the contract's order.created
     */
    public static function receive(StoreConnection $connection, array $data, string $eventId): StoreOrder
    {
        $existing = self::find($connection, $data['external_order_id']);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($connection, $data, $eventId) {
                $order = new StoreOrder([
                    'store_connection_id' => $connection->id,
                    'external_order_id' => $data['external_order_id'],
                    'event_id' => $eventId,
                    'customer_name' => $data['customer']['name'] ?? null,
                    'customer_phone' => $data['customer']['phone'] ?? null,
                    'delivery_address' => $data['customer']['address'] ?? null,
                    'delivery_area' => $data['customer']['area'] ?? null,
                    'payment_method' => $data['payment']['method'],
                    'amount_paid' => $data['payment']['amount_paid'] ?? 0,
                    'shipping_amount' => $data['shipping_amount'] ?? 0,
                    'discount_amount' => $data['discount_amount'] ?? 0,
                    'note' => $data['note'] ?? null,
                    'placed_at' => Carbon::parse($data['placed_at'])->timezone(config('app.timezone')),
                    'order_type' => $data['order_type'] ?? null,
                    // A delivery app's order, or a food shop's own-website menu order: the kitchen first, the bill later.
                    'to_kitchen' => $connection->sendsToKitchen() || collect($data['items'])->contains(fn ($item) => filled($item['menu_item_id'] ?? null)),
                ]);
                $order->shop_id = $connection->shop_id;
                $order->save();

                $byProduct = StoreProduct::where('store_connection_id', $connection->id)->whereIn('product_id', array_filter(array_column($data['items'], 'product_id')))->pluck('product_id', 'product_id');
                $bySku = StoreProduct::where('store_connection_id', $connection->id)->whereIn('external_sku', array_filter(array_column($data['items'], 'external_sku')))->pluck('product_id', 'external_sku');

                foreach ($data['items'] as $item) {
                    $order->items()->create([
                        'shop_id' => $connection->shop_id,
                        // A product this connection doesn't carry stays unmatched for a person to sort out.
                        'product_id' => $byProduct[$item['product_id'] ?? 0] ?? $bySku[$item['external_sku'] ?? ''] ?? null,
                        'external_sku' => $item['external_sku'] ?? null,
                        'product_name' => $item['name'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'menu_item_id' => filled($item['menu_item_id'] ?? null) ? (int) $item['menu_item_id'] : null,
                        'option_ids' => filled($item['option_ids'] ?? null) ? array_values(array_map('intval', $item['option_ids'])) : null,
                    ]);
                }

                // A food shop's delivery platform (Food group P2) or own website: matched to menu items, with a time to decide by.
                if ($order->to_kitchen) {
                    PlatformOrders::received($order, $connection);
                }

                return $order;
            });
        } catch (UniqueConstraintViolationException) {
            // Two deliveries of one order at the same moment; the other one won.
            return self::find($connection, $data['external_order_id']);
        }
    }

    /**
     * Before a decision it closes. After one a sale exists, with stock and
     * money behind it, so a person decides: this only raises a flag.
     */
    public static function cancelFromStore(StoreOrder $order, ?string $reason): StoreOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = self::lock($order);

            if ($order->status === StoreOrderStatus::Pending) {
                $order->update(['status' => StoreOrderStatus::Cancelled, 'cancel_reason' => $reason, 'decided_at' => now()]);
            } elseif ($order->status === StoreOrderStatus::Accepted && $order->cancel_flagged_at === null) {
                $order->update(['cancel_flagged_at' => now(), 'cancel_reason' => $reason]);
                StoreEvents::forOrder($order, 'order.cancel_flagged');
            }

            return $order;
        });
    }

    /** The screen's answer once someone has dealt with a store's cancel request. */
    public static function clearCancelFlag(StoreOrder $order): void
    {
        $order->update(['cancel_flagged_at' => null]);
    }

    /**
     * @param  array<int, int>  $removedItemIds  lines the shop isn't selling
     */
    public static function accept(StoreOrder $order, array $removedItemIds, float $invoiceDiscount, ?int $customerId, float $amountPaid, int $userId, ?string $paymentMethod = null, ?int $shopAccountId = null): Sale
    {
        return DB::transaction(function () use ($order, $removedItemIds, $invoiceDiscount, $customerId, $amountPaid, $userId, $paymentMethod, $shopAccountId) {
            $order = self::lock($order);

            self::assertDecidable($order);

            $shop = Shop::findOrFail($order->shop_id);

            $connection = StoreConnection::withoutGlobalScopes()->findOrFail($order->store_connection_id);

            if ($order->is_test) {
                throw ValidationException::withMessages(['order' => 'This is a test order from the developer guide, so it can\'t be accepted. Reject it to send order.rejected to the website.']);
            }

            // A delivery platform's or own website's menu order goes to the kitchen first and is billed when it leaves (PlatformOrders).
            if ($order->to_kitchen) {
                throw ValidationException::withMessages(['order' => $connection->sendsToKitchen()
                    ? 'This order goes to the kitchen: accept it from Platform Orders.'
                    : 'This order goes to the kitchen: use Accept into the kitchen.']);
            }

            if (! $connection->featureOn()) {
                throw ValidationException::withMessages(['order' => $connection->driver->isMarketplace()
                    ? 'Daraz orders aren\'t available for this shop, so this order can\'t be accepted.'
                    : 'Online store isn\'t enabled for this shop, so this order can\'t be accepted.']);
            }

            try {
                // A food business is exempt, as from the monthly sales limit (owner, 2026-11-28).
                if (! $shop->isFood()) {
                    app(Entitlements::class)->ensureCanAdd($shop, LimitKey::OnlineOrdersPerMonth);
                }
            } catch (UsageLimitReached) {
                throw ValidationException::withMessages(['order' => 'You\'ve reached this month\'s online orders on your plan. This order is kept, and can be accepted once you have room.']);
            }

            $items = $order->items()->get();
            $keeping = $items->reject(fn (StoreOrderItem $item) => in_array($item->id, $removedItemIds, true));

            if ($keeping->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Keep at least one item on the order.']);
            }

            if (($unmatched = $keeping->firstWhere('product_id', null)) !== null) {
                throw ValidationException::withMessages(['lines' => "Choose the product for \"{$unmatched->product_name}\", or remove it."]);
            }

            if ($customerId !== null && ! Customer::where('shop_id', $order->shop_id)->whereKey($customerId)->exists()) {
                throw ValidationException::withMessages(['customerId' => 'Choose one of your customers.']);
            }

            // CreateSale locks products in line order, so a fixed order can't deadlock against another acceptance.
            $lines = $keeping->sortBy(['product_id', 'id'])->map(fn (StoreOrderItem $item) => [
                'product_id' => $item->product_id,
                'quantity' => $item->quantity,
                'discount' => 0.0,
                // What the customer was charged, whatever the shop's list price is.
                'custom_price' => (float) $item->unit_price,
            ])->values()->all();

            $sale = CreateSale::handle(
                lines: $lines,
                invoiceDiscount: $invoiceDiscount,
                customerId: $customerId,
                userId: $userId,
                saleDate: now()->toDateString(),
                amountPaid: $amountPaid,
                shopId: $order->shop_id,
                // Online orders sell from, and are recorded at, Main: never wherever the accepting staff member works.
                attributes: ['source' => $connection->driver->saleSource()->value, 'branch_id' => \App\Support\BranchContext::current()->mainBranchIdFor((int) $order->shop_id)],
                paymentMethod: $paymentMethod,
                shopAccountId: $shopAccountId,
                deliveryCharge: self::deliveryChargeFor($order),
            );

            $total = (float) $sale->total;

            if ($amountPaid > $total) {
                throw ValidationException::withMessages(['amountPaid' => 'Amount paid cannot be more than the sale total (Rs '.number_format($total, 2).').']);
            }

            if ($customerId === null && $amountPaid < $total) {
                throw ValidationException::withMessages(['customerId' => 'A customer is required when the order is not fully paid.']);
            }

            StoreOrderItem::whereIn('id', $items->pluck('id')->diff($keeping->pluck('id')))->update(['removed' => true]);

            $order->update([
                'status' => StoreOrderStatus::Accepted,
                'customer_id' => $customerId,
                'sale_id' => $sale->id,
                'decided_by' => $userId,
                'decided_at' => now(),
            ]);

            StoreEvents::forOrder($order, 'order.accepted');

            // A marketplace collects from the buyer and pays out net of its fees (O6): the
            // sale's money is owed by the marketplace, held as a courier holds COD (O4).
            if ($connection->driver->isMarketplace()) {
                Shipments::recordMarketplace($sale, $order, $userId);
            }

            return $sale;
        });
    }

    public static function reject(StoreOrder $order, string $reason, int $userId): StoreOrder
    {
        return DB::transaction(function () use ($order, $reason, $userId) {
            $order = self::lock($order);

            self::assertDecidable($order);

            $order->update([
                'status' => StoreOrderStatus::Rejected,
                'reject_reason' => $reason,
                'decided_by' => $userId,
                'decided_at' => now(),
            ]);

            StoreEvents::forOrder($order, 'order.rejected', ['reason' => $reason]);

            return $order;
        });
    }

    public static function updateFulfillment(StoreOrder $order, FulfillmentStatus $status): StoreOrder
    {
        return DB::transaction(function () use ($order, $status) {
            $order = self::lock($order);

            if ($order->status !== StoreOrderStatus::Accepted) {
                throw ValidationException::withMessages(['fulfillment' => 'Only accepted orders can be updated.']);
            }

            if ($order->fulfillment_status === FulfillmentStatus::Delivered) {
                throw ValidationException::withMessages(['fulfillment' => 'This order is already delivered.']);
            }

            if ($order->fulfillment_status !== null && $status->step() <= $order->fulfillment_status->step()) {
                throw ValidationException::withMessages(['fulfillment' => 'This order is already past "'.$status->label().'".']);
            }

            $order->update(['fulfillment_status' => $status, 'fulfillment_updated_at' => now()]);

            StoreEvents::forOrder($order, 'order.fulfillment_changed', ['fulfillment_status' => $status->value]);

            return $order;
        });
    }

    /**
     * Sets the product on a line, and remembers the store's code for it so its next
     * order matches by itself, unless another product already uses that code.
     */
    public static function mapItem(StoreOrderItem $item, Product $product): void
    {
        $order = $item->order;

        if (! $order->isDecidable() || (int) $product->shop_id !== (int) $order->shop_id) {
            throw ValidationException::withMessages(['lines' => 'That product can\'t be used on this order.']);
        }

        if (($reason = $product->blocksOnlinePublishing()) !== null) {
            throw ValidationException::withMessages(['lines' => "{$product->name} can't be sold online: {$reason}."]);
        }

        $item->update(['product_id' => $product->id]);

        if (filled($item->external_sku) && ! StoreProduct::where('store_connection_id', $order->store_connection_id)->where('external_sku', $item->external_sku)->exists()) {
            StoreConnections::setExternalSku($order->connection()->firstOrFail(), $product, $item->external_sku);
        }
    }

    /**
     * The store's delivery charge, part of the sale for an online seller (O2,
     * OnlineTool::Delivery). Any other shop's sale records the goods only, as before.
     */
    public static function deliveryChargeFor(StoreOrder $order): float
    {
        return Shop::find($order->shop_id)?->usesTool(\App\Enums\OnlineTool::Delivery) ? round((float) $order->shipping_amount, 2) : 0.0;
    }

    public static function find(StoreConnection $connection, string $externalOrderId): ?StoreOrder
    {
        return StoreOrder::where('store_connection_id', $connection->id)->where('external_order_id', $externalOrderId)->first();
    }

    protected static function lock(StoreOrder $order): StoreOrder
    {
        return StoreOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    protected static function assertDecidable(StoreOrder $order): void
    {
        if (! $order->isDecidable()) {
            throw ValidationException::withMessages(['order' => 'This order has already been '.strtolower($order->status->label()).'.']);
        }
    }
}
