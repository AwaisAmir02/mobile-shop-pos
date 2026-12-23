<?php

namespace App\Actions;

use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\FoodOrderType;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Models\Customer;
use App\Models\CustomerDeposit;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\MenuItem;
use App\Models\ModifierOption;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\FoodCharges;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Food orders (Food group P1): opened at a table, at the counter or for
 * delivery, filled from the menu, sent to the kitchen on tickets (KOTs, one
 * per station each time), and billed. Nothing here moves stock or money
 * until bill(): each share of the order is its own Sale through CreateSale
 * (menu lines through ServiceLines, products sold as they are as product
 * lines), so each share gets its own payment method and so its own tax rate
 * (FoodCharges), and every report, the ledger and the dues read it as any
 * other sale.
 *
 * A line not yet sent can be changed or removed freely. A line the kitchen
 * has can only be voided, with a reason (the screen asks for the
 * sales-edit-cancel permission), and stays on the order, struck through.
 */
class FoodOrders
{
    /**
     * @param  array{order_type: string, dining_table_id?: mixed, waiter_id?: mixed, customer_id?: mixed, guests?: mixed, note?: ?string,
     *     delivery_name?: ?string, delivery_phone?: ?string, delivery_address?: ?string, delivery_charge?: mixed}  $data
     */
    public static function open(Shop $shop, array $data, ?int $userId): FoodOrder
    {
        $type = FoodOrderType::tryFrom((string) ($data['order_type'] ?? ''));

        if ($type === null || ! in_array($type, FoodOrderType::offeredBy($shop), true)) {
            throw ValidationException::withMessages(['orderType' => 'Choose dine-in, takeaway or delivery.']);
        }

        return DB::transaction(function () use ($shop, $data, $type, $userId) {
            $attributes = self::details($shop, $type, $data, null);
            $today = BatchExpiry::today();
            $number = (int) FoodOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->whereDate('order_date', $today)->lockForUpdate()->max('number') + 1;

            return FoodOrder::create($attributes + [
                'shop_id' => $shop->id,
                'number' => $number,
                'order_date' => $today,
                'order_type' => $type,
                'status' => FoodOrderStatus::Open,
                'opened_by' => $userId,
            ]);
        });
    }

    /** The waiter, guests, note, customer and delivery details of an open order. */
    public static function update(FoodOrder $order, array $data): FoodOrder
    {
        self::assertOpen($order);
        $order->update(self::details($order->shop, $order->order_type, $data + ['dining_table_id' => $order->dining_table_id], $order));

        return $order;
    }

    /** Moves a dine-in order to another free table. */
    public static function moveTable(FoodOrder $order, int $tableId): FoodOrder
    {
        self::assertOpen($order);

        if ($order->order_type !== FoodOrderType::DineIn) {
            throw ValidationException::withMessages(['tableId' => 'Only a dine-in order sits at a table.']);
        }

        $order->update(['dining_table_id' => self::freeTable($order->shop_id, $tableId, $order)->id]);

        return $order;
    }

    /**
     * Adds a menu item with its add-ons. The same item with the same add-ons
     * and note, not yet sent, is counted up on the same line.
     *
     * @param  list<int|string>  $optionIds
     */
    public static function addMenuItem(FoodOrder $order, int $menuItemId, int $quantity, array $optionIds = [], ?string $note = null, ?float $unitPrice = null, bool $byGuest = false): FoodOrderItem
    {
        self::assertOpen($order);
        // P2: a guest's line from the table's QR page waits for staff unless the shop lets it straight through.
        $status = $byGuest && $order->shop->qr_orders_need_approval ? FoodItemStatus::Pending : FoodItemStatus::New;

        $item = MenuItem::withoutGlobalScopes()->where('shop_id', $order->shop_id)->with(['modifierGroups.options', 'category'])->find($menuItemId);

        if ($item === null || ! $item->is_active) {
            throw ValidationException::withMessages(['menuItem' => 'That item isn\'t on your menu.']);
        }

        if (! $item->is_available) {
            throw ValidationException::withMessages(['menuItem' => $item->name.' is marked as finished for today.']);
        }

        if ($quantity < 1 || $quantity > 999) {
            throw ValidationException::withMessages(['quantity' => 'Enter how many, from 1 to 999.']);
        }

        // A delivery platform's line (P2, priced by the platform) carries its own choices in its name: no required pick here.
        $modifiers = self::chosenModifiers($item, array_map('intval', $optionIds), $unitPrice === null);
        $note = filled($note) ? mb_substr(trim($note), 0, 150) : null;
        // A delivery platform's order (P2) keeps what its customer was charged.
        $unitPrice = $unitPrice !== null ? round(max(0.0, $unitPrice), 2) : round((float) $item->price + array_sum(array_column($modifiers, 'price')), 2);

        $same = FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->where('menu_item_id', $item->id)->where('status', $status->value)->where('by_guest', $byGuest)->get()
            ->first(fn (FoodOrderItem $line) => $line->optionIds() == array_column($modifiers, 'option_id') && $line->note === $note && (float) $line->unit_price === $unitPrice);

        if ($same !== null) {
            $same->update(['quantity' => min(999, $same->quantity + $quantity)]);

            return $same;
        }

        return FoodOrderItem::create([
            'shop_id' => $order->shop_id,
            'food_order_id' => $order->id,
            'menu_item_id' => $item->id,
            'name' => mb_substr($item->name, 0, 150),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'modifiers' => $modifiers === [] ? null : $modifiers,
            'note' => $note,
            'kitchen_station_id' => $item->stationId(),
            'status' => $status,
            'by_guest' => $byGuest,
        ]);
    }

    /**
     * Guest lines from the table's QR page (P2): approved, they go straight to
     * the kitchen on one ticket. Returns the ticket number, or null.
     */
    public static function approveGuestItems(FoodOrder $order): ?int
    {
        self::assertOpen($order);
        FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->where('status', FoodItemStatus::Pending->value)->update(['status' => FoodItemStatus::New->value]);

        return self::send($order->fresh());
    }

    /** A guest line staff won't serve: taken off, never billed or cooked. */
    public static function declineGuestItem(FoodOrderItem $line): void
    {
        self::assertOpen($line->order);

        if ($line->status === FoodItemStatus::Pending) {
            $line->delete();
        }
    }

    /** Adds a product sold as it is (a cold drink, a cake slice from the counter): it doesn't go to the kitchen. */
    public static function addProduct(FoodOrder $order, int $productId, int|float|string $quantity): FoodOrderItem
    {
        self::assertOpen($order);

        $product = Product::withoutGlobalScopes()->where('shop_id', $order->shop_id)->find($productId);

        if ($product === null) {
            throw ValidationException::withMessages(['product' => 'That product isn\'t in your stock.']);
        }

        $product->unit->assertQuantity($quantity, 'quantity', $product->name);
        $already = Quantity::sum(FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->where('product_id', $product->id)->where('status', '!=', FoodItemStatus::Void->value)->whereNull('sale_id')->pluck('quantity'));

        // Round B: the order is billed at its own branch, so only that branch's stock counts.
        $pool = \App\Support\BranchStock::pool((int) $order->shop_id, $order->branch_id !== null ? (int) $order->branch_id : null);

        if ($pool === null && Quantity::compare($product->stock_quantity, Quantity::add($already, $quantity)) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Only '.$product->stockLabel().' of '.$product->name.' left in stock.']);
        }

        if ($pool !== null) {
            \App\Support\BranchStock::assertCovers($product, Quantity::add($already, $quantity), $pool, 'quantity');
        }

        return FoodOrderItem::create([
            'shop_id' => $order->shop_id,
            'food_order_id' => $order->id,
            'product_id' => $product->id,
            'name' => mb_substr($product->name, 0, 150),
            'quantity' => Quantity::normalize($quantity),
            'unit_price' => round((float) $product->price, 2),
            'status' => FoodItemStatus::Ready,
        ]);
    }

    public static function setQuantity(FoodOrderItem $line, int $quantity): void
    {
        self::assertOpen($line->order);
        self::assertUnsent($line);

        if ($quantity < 1 || $quantity > 999) {
            throw ValidationException::withMessages(['quantity' => 'Enter how many, from 1 to 999. To take it off, remove it.']);
        }

        $line->update(['quantity' => $quantity]);
    }

    /** Takes off a line the kitchen doesn't have yet. */
    public static function remove(FoodOrderItem $line): void
    {
        self::assertOpen($line->order);
        self::assertUnsent($line);
        $line->delete();
    }

    /**
     * Sends every line not yet sent to the kitchen: one ticket number for this
     * send, printed per station. Returns the ticket number, or null when there
     * was nothing to send.
     */
    public static function send(FoodOrder $order): ?int
    {
        self::assertOpen($order);

        return DB::transaction(function () use ($order) {
            $lines = FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->where('status', FoodItemStatus::New->value)->lockForUpdate()->get();

            if ($lines->isEmpty()) {
                return null;
            }

            $number = (int) FoodOrderItem::withoutGlobalScopes()->where('shop_id', $order->shop_id)->where('sent_at', '>=', \Carbon\CarbonImmutable::parse(BatchExpiry::today(), \App\Services\Billing\Entitlements::TIMEZONE)->startOfDay()->utc())->max('kot_number') + 1;

            foreach ($lines as $line) {
                $line->update(['status' => FoodItemStatus::Sent, 'kot_number' => $number, 'sent_at' => now()]);
            }

            // P2: to the station printers through the shop's print agent, when it has any (browser printing stays).
            PrintJobs::forTicket($order, $number);

            return $number;
        });
    }

    /** The kitchen has it ready (the kitchen display). */
    public static function markReady(FoodOrderItem $line): void
    {
        if ($line->status === FoodItemStatus::Sent) {
            $line->update(['status' => FoodItemStatus::Ready, 'ready_at' => now()]);
        }
    }

    /** A line the kitchen has, taken off the bill with a reason. Nothing it would have used is taken from stock. */
    public static function void(FoodOrderItem $line, string $reason, ?int $userId): void
    {
        self::assertOpen($line->order);

        if ($line->status === FoodItemStatus::New || $line->status === FoodItemStatus::Pending) {
            $line->delete();

            return;
        }

        if ($line->status === FoodItemStatus::Void) {
            return;
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['voidReason' => 'Say why it is coming off: the kitchen already has it.']);
        }

        $line->update(['status' => FoodItemStatus::Void, 'voided_at' => now(), 'voided_by' => $userId, 'void_reason' => mb_substr(trim($reason), 0, 150)]);
    }

    /** Cancels an open order that won't be billed. Lines already sent need a reason. */
    public static function cancel(FoodOrder $order, ?string $reason, ?int $userId): void
    {
        self::assertOpen($order);
        $sent = $order->items()->whereIn('status', [FoodItemStatus::Sent->value, FoodItemStatus::Ready->value])->exists();

        if ($sent && blank($reason)) {
            throw ValidationException::withMessages(['cancelReason' => 'The kitchen already has some of it: say why the order is cancelled.']);
        }

        DB::transaction(function () use ($order, $reason, $userId) {
            $order->items()->where('status', FoodItemStatus::New->value)->delete();
            $order->items()->whereIn('status', [FoodItemStatus::Sent->value, FoodItemStatus::Ready->value])->update(['status' => FoodItemStatus::Void->value, 'voided_at' => now(), 'voided_by' => $userId, 'void_reason' => 'Order cancelled']);
            $order->update(['status' => FoodOrderStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);
        });
    }

    /**
     * What a share would come to, the billing screen's preview: the same
     * FoodCharges calculation CreateSale makes.
     *
     * @param  array<int|string, int|float|string>  $quantities  order line id => quantity on this share
     * @return array{items: float, discount: float, delivery: float, service_charge: float, tax_amount: float, tax_rate: ?float, tax_inclusive: bool, tip: float, total: float}
     */
    public static function preview(FoodOrder $order, array $quantities, float $discount, float $tip, ?string $paymentMethod, ?int $shopAccountId, bool $withDelivery, bool $withDeposit = false): array
    {
        $lines = FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->get()->keyBy('id');
        $items = 0.0;

        foreach ($quantities as $id => $quantity) {
            $line = $lines->get((int) $id);

            if ($line !== null && $line->status->isBillable() && $line->sale_id === null) {
                $items += Quantity::money($line->unit_price, $quantity);
            }
        }

        $items = round($items, 2);
        $discount = round(min(max(0.0, $discount), $items), 2);
        $delivery = $withDelivery ? round((float) $order->delivery_charge, 2) : 0.0;
        $charges = FoodCharges::compute($order->shop, $order->order_type, $items - $discount, $paymentMethod, $shopAccountId);
        $tip = round(max(0.0, $tip), 2);
        $total = round($items - $discount + $delivery + $charges['added'] + $tip, 2);
        // P2: a booking's deposit comes off the first share's bill.
        $deposit = $withDeposit ? round(min($total, self::bookingDeposits($order)->sum(fn (CustomerDeposit $d) => $d->remaining())), 2) : 0.0;

        return [
            'items' => $items,
            'discount' => $discount,
            'delivery' => $delivery,
            'service_charge' => $charges['service_charge'],
            'tax_amount' => $charges['tax_amount'],
            'tax_rate' => $charges['tax_rate'],
            'tax_inclusive' => $charges['tax_inclusive'],
            'tip' => $tip,
            'total' => $total,
            'deposit' => $deposit,
            'due' => round($total - $deposit, 2),
        ];
    }

    /**
     * The deposits taken when this table was booked (P2, TableReservations),
     * still holding money: spent on the bill when the party is billed.
     *
     * @return \Illuminate\Support\Collection<int, CustomerDeposit>
     */
    public static function bookingDeposits(FoodOrder $order): \Illuminate\Support\Collection
    {
        $bookings = \App\Models\TableReservation::withoutGlobalScopes()->where('food_order_id', $order->id)->pluck('id');

        return $bookings->isEmpty() ? collect() : CustomerDeposit::withoutGlobalScopes()->whereIn('table_reservation_id', $bookings)
            ->where('status', \App\Enums\RecordStatus::Active->value)->orderBy('id')->get()->filter(fn (CustomerDeposit $d) => $d->remaining() > 0)->values();
    }

    /**
     * Bills the order: each share becomes its own Sale. The shares together
     * must cover every line still on the order exactly; a line split across
     * shares (2 of 3 teas on one, 1 on the other) is split into one line per
     * share first. The delivery charge goes on the first share.
     *
     * Share: quantities (order line id => quantity), discount, tip,
     * payment_method (cash | account | null = not paid now: on the customer's
     * account, or cash a rider will collect), shop_account_id, amount_paid
     * (null = the whole share when a method is given), and more_payments: the
     * share paid in several parts (an equal split, FoodEqualSplits), each
     * {payment_method, shop_account_id, amount} recorded after the first.
     *
     * @param  list<array{quantities: array<int|string, mixed>, discount?: mixed, tip?: mixed, payment_method?: ?string, shop_account_id?: mixed, amount_paid?: mixed}>  $shares
     * @return list<Sale>
     */
    public static function bill(FoodOrder $order, array $shares, ?int $userId, ?SaleSource $source = null): array
    {
        self::assertOpen($order);
        $shop = $order->shop;
        // A delivery platform's order (P2) is billed as that platform's sale; everything else is a food order.
        $source ??= SaleSource::FoodOrder;

        if ($shares === []) {
            throw ValidationException::withMessages(['shares' => 'There is nothing to bill.']);
        }

        return DB::transaction(function () use ($order, $shares, $shop, $userId, $source) {
            $order = FoodOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            self::assertOpen($order);
            $lines = FoodOrderItem::withoutGlobalScopes()->where('food_order_id', $order->id)->lockForUpdate()->get()->keyBy('id');
            $billable = $lines->filter(fn (FoodOrderItem $line) => $line->status->isBillable() && $line->sale_id === null);

            if ($lines->contains(fn (FoodOrderItem $line) => $line->status === FoodItemStatus::Pending)) {
                throw ValidationException::withMessages(['shares' => 'A guest ordered from the table: approve or decline their items first.']);
            }

            if ($billable->isEmpty()) {
                throw ValidationException::withMessages(['shares' => 'There is nothing on this order to bill.']);
            }

            // A platform's order (P2) is delivered by its own rider; ours needs where to go.
            if ($order->order_type === FoodOrderType::Delivery && $order->store_order_id === null && (blank($order->delivery_phone) || blank($order->delivery_address))) {
                throw ValidationException::withMessages(['deliveryAddress' => 'A delivery needs the customer\'s phone and address before it is billed.']);
            }

            self::assertCovers($billable, $shares);
            $sales = [];

            foreach (array_values($shares) as $i => $share) {
                $quantities = array_filter(array_map(fn ($q) => Quantity::normalize($q === '' || $q === null ? 0 : $q), $share['quantities'] ?? []), fn ($q) => Quantity::compare($q, 0) > 0);

                if ($quantities === []) {
                    continue;
                }

                $tip = round(max(0.0, (float) ($share['tip'] ?? 0)), 2);

                if ($tip > 0 && ! $shop->food_tips_enabled) {
                    throw ValidationException::withMessages(["shares.{$i}.tip" => 'Tips are switched off on Food Setup.']);
                }

                if ($tip > 0 && $order->waiter_id === null) {
                    throw ValidationException::withMessages(["shares.{$i}.tip" => 'Choose who took the order first: the tip is theirs.']);
                }

                $method = filled($share['payment_method'] ?? null) ? (string) $share['payment_method'] : null;
                $accountId = filled($share['shop_account_id'] ?? null) ? (int) $share['shop_account_id'] : null;
                $discount = (float) ($share['discount'] ?? 0);
                $withDelivery = $sales === [] && $order->order_type === FoodOrderType::Delivery;
                $figures = self::preview($order, $quantities, $discount, $tip, $method, $accountId, $withDelivery, $sales === []);
                $paid = $method === null ? 0.0 : (filled($share['amount_paid'] ?? null) ? round((float) $share['amount_paid'], 2) : $figures['due']);
                $more = array_values(array_filter($share['more_payments'] ?? [], fn (array $part) => round((float) $part['amount'], 2) > 0));
                $paidNow = round($paid + array_sum(array_map(fn (array $part) => round((float) $part['amount'], 2), $more)), 2);

                if ($paid < 0 || $paidNow > $figures['due'] + 0.009 || ($more !== [] && $method === null)) {
                    throw ValidationException::withMessages(["shares.{$i}.amount_paid" => 'The amount paid can\'t be more than the share (Rs '.number_format($figures['due'], 2).').']);
                }

                // A booking's deposit pays first, then this share's own payment.
                $prepaid = [];
                $left = $figures['deposit'];

                foreach ($left > 0 ? self::bookingDeposits($order) : [] as $deposit) {
                    $take = round(min($left, $deposit->remaining()), 2);

                    if ($take > 0) {
                        $prepaid[] = ['method' => \App\Enums\SalePaymentMethod::Deposit->value, 'id' => $deposit->id, 'amount' => $take];
                        $left = round($left - $take, 2);
                    }
                }

                if ($paidNow < $figures['due'] - 0.009 && $order->customer_id === null && $order->order_type !== FoodOrderType::Delivery) {
                    throw ValidationException::withMessages(["shares.{$i}.amount_paid" => 'Part paid: choose the customer whose account the rest goes on.']);
                }

                [$productLines, $menuLines, $billedLines] = self::shareLines($order, $lines, $quantities);

                $sale = CreateSale::handle(
                    lines: $productLines,
                    invoiceDiscount: $figures['discount'],
                    customerId: $order->customer_id,
                    userId: $userId,
                    saleDate: BatchExpiry::today(),
                    amountPaid: $paid,
                    shopId: $shop->id,
                    // Round B: billed at, and its products sold from, the order's own branch.
                    attributes: ['source' => $source, 'branch_id' => $order->branch_id],
                    paymentMethod: $method,
                    shopAccountId: $accountId,
                    deliveryCharge: $figures['delivery'],
                    // A platform's order may come without the customer's details (its own rider delivers): nothing to save then.
                    delivery: $order->order_type === FoodOrderType::Delivery && filled($order->delivery_phone) && filled($order->delivery_address) ? ['name' => $order->delivery_name ?: ($order->customer?->name ?? 'Customer'), 'phone' => $order->delivery_phone, 'address' => $order->delivery_address] : null,
                    services: $menuLines,
                    prepaid: $prepaid,
                    food: ['order_type' => $order->order_type, 'tip' => $tip, 'tip_employee_id' => $tip > 0 ? $order->waiter_id : null, 'food_order_id' => $order->id],
                );

                foreach ($more as $part) {
                    RecordSalePayment::handle($sale, round((float) $part['amount'], 2), $userId, $part['payment_method'], $part['shop_account_id'] ?? null);
                }

                FoodOrderItem::withoutGlobalScopes()->whereIn('id', $billedLines)->update(['sale_id' => $sale->id]);
                PrintJobs::forReceipt($sale);
                $sales[] = $sale;
            }

            $order->update(['status' => FoodOrderStatus::Billed, 'billed_at' => now()]);

            return $sales;
        });
    }

    /**
     * CancelSale on a food bill (ServiceLines::cancelWith): its lines go back
     * to the order unbilled and the order opens again, so it can be billed
     * afresh (a wrong payment method, a wrong share).
     */
    public static function billCancelled(Sale $sale): void
    {
        if ($sale->food_order_id === null) {
            return;
        }

        FoodOrderItem::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
        // A platform's order (P2) is back in the kitchen, to be picked up and billed again.
        \App\Models\StoreOrder::withoutGlobalScopes()->where('sale_id', $sale->id)->whereNotNull('food_order_id')->update(['sale_id' => null]);
        FoodOrder::withoutGlobalScopes()->whereKey($sale->food_order_id)->where('status', FoodOrderStatus::Billed->value)->update(['status' => FoodOrderStatus::Open->value, 'billed_at' => null]);
    }

    /**
     * The share's lines for CreateSale, splitting an order line whose quantity
     * is shared out. Returns [product lines, menu lines, order line ids].
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<int>}
     */
    protected static function shareLines(FoodOrder $order, \Illuminate\Support\Collection $lines, array $quantities): array
    {
        $products = [];
        $menu = [];
        $ids = [];

        foreach ($quantities as $id => $quantity) {
            $line = FoodOrderItem::withoutGlobalScopes()->whereKey((int) $id)->lockForUpdate()->firstOrFail();

            if (Quantity::compare($quantity, $line->quantity) < 0) {
                // Part of this line goes on another share: this share takes its part as a line of its own.
                $part = $line->replicate();
                $part->quantity = $quantity;
                $part->save();
                $line->update(['quantity' => Quantity::subtract($line->quantity, $quantity)]);
                $line = $part;
            }

            $ids[] = $line->id;

            if ($line->product_id !== null) {
                $products[] = ['product_id' => $line->product_id, 'quantity' => Quantity::normalize($line->quantity), 'discount' => 0, 'custom_price' => (float) $line->unit_price];

                continue;
            }

            $menu[] = [
                'kind' => SaleLineKind::Menu->value,
                'menu_item_id' => $line->menu_item_id,
                'food_order_item_id' => $line->id,
                'name' => $line->modifiers ? mb_substr($line->name.' ('.$line->modifierText().')', 0, 255) : $line->name,
                'unit_price' => (string) (float) $line->unit_price,
                'quantity' => (int) $line->quantity,
                'discount' => '0',
            ];
        }

        return [$products, $menu, $ids];
    }

    /**
     * The shares between them bill every line still on the order, in full,
     * and nothing else.
     *
     * @param  \Illuminate\Support\Collection<int, FoodOrderItem>  $billable
     */
    protected static function assertCovers(\Illuminate\Support\Collection $billable, array $shares): void
    {
        $given = [];

        foreach ($shares as $share) {
            foreach ($share['quantities'] ?? [] as $id => $quantity) {
                if ($quantity === '' || $quantity === null) {
                    continue;
                }

                if (! is_numeric($quantity) || Quantity::compare($quantity, 0) < 0) {
                    throw ValidationException::withMessages(['shares' => 'A share has a quantity that isn\'t a number.']);
                }

                if (! $billable->has((int) $id)) {
                    throw ValidationException::withMessages(['shares' => 'A share has a line that isn\'t on this order any more.']);
                }

                $line = $billable->get((int) $id);

                if ($line->menu_item_id !== null && ! Quantity::isWhole($quantity)) {
                    throw ValidationException::withMessages(['shares' => $line->name.' is shared by the piece: whole numbers only.']);
                }

                $given[(int) $id] = Quantity::add($given[(int) $id] ?? 0, $quantity);
            }
        }

        foreach ($billable as $id => $line) {
            if (Quantity::compare($given[$id] ?? 0, $line->quantity) !== 0) {
                throw ValidationException::withMessages(['shares' => 'The shares must add up to everything on the order: '.$line->name.' is '.Quantity::plain($line->quantity).', the shares have '.Quantity::plain($given[$id] ?? 0).'.']);
            }
        }
    }

    /**
     * Staff's rules for add-on choices, used for website orders too (WebsiteOrders).
     *
     * @return list<array{option_id: int, group: string, name: string, price: float}>
     */
    public static function chosenModifiers(MenuItem $item, array $optionIds, bool $required = true): array
    {
        $chosen = [];

        foreach ($item->modifierGroups as $group) {
            $picked = $group->options->filter(fn (ModifierOption $option) => in_array($option->id, $optionIds, true));

            if ($required && $picked->count() < $group->min_choices) {
                throw ValidationException::withMessages(['options' => 'Choose '.($group->min_choices === 1 ? 'a' : $group->min_choices).' '.mb_strtolower($group->name).' for '.$item->name.'.']);
            }

            if ($group->max_choices > 0 && $picked->count() > $group->max_choices) {
                throw ValidationException::withMessages(['options' => 'Up to '.$group->max_choices.' '.mb_strtolower($group->name).' for '.$item->name.'.']);
            }

            foreach ($picked as $option) {
                $chosen[] = ['option_id' => $option->id, 'group' => $group->name, 'name' => $option->name, 'price' => round((float) $option->price, 2)];
            }
        }

        $known = array_column($chosen, 'option_id');

        foreach ($optionIds as $id) {
            if (! in_array($id, $known, true)) {
                throw ValidationException::withMessages(['options' => 'That choice isn\'t offered on '.$item->name.'.']);
            }
        }

        return $chosen;
    }

    /** @return array<string, mixed> */
    protected static function details(Shop $shop, FoodOrderType $type, array $data, ?FoodOrder $order): array
    {
        $attributes = [
            'store_order_id' => $order?->store_order_id ?? (filled($data['store_order_id'] ?? null) ? (int) $data['store_order_id'] : null),
            'waiter_id' => null,
            'customer_id' => null,
            'guests' => filled($data['guests'] ?? null) ? max(1, min(99, (int) $data['guests'])) : null,
            'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 255) : null,
            'dining_table_id' => null,
            'delivery_name' => null,
            'delivery_phone' => null,
            'delivery_address' => null,
            'delivery_charge' => 0,
        ];

        if (filled($data['waiter_id'] ?? null)) {
            $waiter = Employee::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->find((int) $data['waiter_id']);
            $attributes['waiter_id'] = $waiter?->id ?? throw ValidationException::withMessages(['waiterId' => 'Choose one of your staff.']);
        }

        if (filled($data['customer_id'] ?? null)) {
            $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) $data['customer_id']);
            $attributes['customer_id'] = $customer?->id ?? throw ValidationException::withMessages(['customerId' => 'Choose one of your customers.']);
        }

        if ($type === FoodOrderType::DineIn) {
            // Tables are a plan row (and a counter can switch dine-in off): no table, no dine-in order.
            if (! $shop->servesDineIn()) {
                throw ValidationException::withMessages(['orderType' => 'Dine-in isn’t on for this business.']);
            }

            if (blank($data['dining_table_id'] ?? null)) {
                throw ValidationException::withMessages(['tableId' => 'Choose the table.']);
            }

            $attributes['dining_table_id'] = self::freeTable($shop->id, (int) $data['dining_table_id'], $order)->id;
        }

        if ($type === FoodOrderType::Delivery) {
            $phone = trim((string) ($data['delivery_phone'] ?? ''));

            if ($phone !== '' && ! \App\Support\PhoneNumber::isPakistaniMobile($phone)) {
                throw ValidationException::withMessages(['deliveryPhone' => 'Enter a mobile number like 0300 1234567.']);
            }

            $charge = (float) ($data['delivery_charge'] ?? 0);

            if ($charge < 0 || $charge > 100000) {
                throw ValidationException::withMessages(['deliveryCharge' => 'Enter the delivery charge in rupees, or 0.']);
            }

            $attributes['delivery_name'] = filled($data['delivery_name'] ?? null) ? mb_substr(trim((string) $data['delivery_name']), 0, 100) : null;
            $attributes['delivery_phone'] = $phone !== '' ? mb_substr($phone, 0, 20) : null;
            $attributes['delivery_address'] = filled($data['delivery_address'] ?? null) ? mb_substr(trim((string) $data['delivery_address']), 0, 300) : null;
            $attributes['delivery_charge'] = round($charge, 2);
        }

        return $attributes;
    }

    protected static function freeTable(int $shopId, int $tableId, ?FoodOrder $order): DiningTable
    {
        $table = DiningTable::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->find($tableId)
            ?? throw ValidationException::withMessages(['tableId' => 'Choose one of your tables.']);

        $taken = FoodOrder::withoutGlobalScopes()->where('dining_table_id', $table->id)->where('status', FoodOrderStatus::Open->value)
            ->when($order !== null, fn ($q) => $q->whereKeyNot($order->id))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['tableId' => $table->name.' already has an open order.']);
        }

        return $table;
    }

    protected static function assertOpen(FoodOrder $order): void
    {
        if ($order->status !== FoodOrderStatus::Open) {
            throw ValidationException::withMessages(['order' => 'This order is '.mb_strtolower($order->status->label()).'.']);
        }
    }

    protected static function assertUnsent(FoodOrderItem $line): void
    {
        if ($line->status !== FoodItemStatus::New) {
            throw ValidationException::withMessages(['quantity' => $line->name.' is with the kitchen already: void it instead.']);
        }
    }
}
