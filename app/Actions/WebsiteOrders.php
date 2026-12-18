<?php

namespace App\Actions;

use App\Enums\FoodOrderType;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StoreConnection;
use App\Models\StoreOrder;
use App\Models\StoreProduct;
use App\Support\PhoneNumber;
use App\Support\StoreAvailability;
use App\Support\WebsiteMenu;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Orders from the shop's own website (docs/channel-api-v1.md, "Your own
 * website"). Every one goes into the one store-order inbox
 * (StoreOrders::receive), whichever way it came:
 *
 *  - the website's own signed order.created, its menu lines checked here as
 *    staff's would be (FoodOrders::chosenModifiers) and priced from the menu;
 *  - the hosted order page, for a website with no backend of its own
 *    (cash on delivery, delivery or takeaway);
 *  - the developer guide's test order, which can only be rejected.
 *
 * A food shop's menu order goes to the kitchen once staff accept it
 * (PlatformOrders::accept), through this connection, not a delivery app's.
 */
class WebsiteOrders
{
    /** Orders one phone may have waiting on one connection before the page asks them to wait. */
    public const PENDING_PER_PHONE = 3;

    public const MAX_LINES = 50;

    /**
     * Menu lines as staff would add them: on the website's menu, not finished,
     * the add-on choices the item offers (required ones included), and the price
     * the menu gives. Product lines are left to the contract's rules.
     *
     * @param  array<string, mixed>  $data
     */
    public static function check(StoreConnection $connection, array $data, Validator $validator): void
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $menuLines = array_filter($items, fn ($line) => is_array($line) && filled($line['menu_item_id'] ?? null));

        foreach ($items as $i => $line) {
            if (is_array($line) && filled($line['option_ids'] ?? null) && blank($line['menu_item_id'] ?? null)) {
                $validator->errors()->add("items.{$i}.option_ids", 'Add-on choices go with a menu_item_id.');
            }
        }

        if ($menuLines === [] || $validator->errors()->isNotEmpty()) {
            return;
        }

        // Sent again: the order already held is what counts, whatever the menu says now.
        if (filled($data['external_order_id'] ?? null) && StoreOrders::find($connection, (string) $data['external_order_id']) !== null) {
            return;
        }

        $shop = Shop::find($connection->shop_id);

        if ($connection->sendsToKitchen()) {
            $validator->errors()->add('items', 'A delivery app\'s connection sends items by external_sku. menu_item_id is for the shop\'s own website.');

            return;
        }

        if (! $shop?->isFood() || ! $shop->usesTool(\App\Enums\FoodTool::Menu) || ! $shop->usesTool(\App\Enums\FoodTool::Orders)) {
            $validator->errors()->add('items', 'This shop has no menu: send product_id or external_sku.');

            return;
        }

        if (count($menuLines) !== count($items)) {
            $validator->errors()->add('items', 'An order is either menu items (for the kitchen) or products, not both.');

            return;
        }

        $type = FoodOrderType::tryFrom((string) ($data['order_type'] ?? FoodOrderType::Delivery->value));

        if (! in_array($type, WebsiteMenu::orderTypes($shop), true)) {
            $validator->errors()->add('order_type', 'This shop doesn\'t take '.($type?->value ?? 'that kind of').' orders from its website.');
        }

        if ($type === FoodOrderType::Delivery && (blank($data['customer']['phone'] ?? null) || blank($data['customer']['address'] ?? null))) {
            $validator->errors()->add('customer.address', 'A delivery needs the customer\'s phone and address.');
        }

        if ($type === FoodOrderType::Takeaway && blank($data['customer']['phone'] ?? null)) {
            $validator->errors()->add('customer.phone', 'Send the customer\'s phone, so the shop can call when it\'s ready.');
        }

        foreach ($menuLines as $i => $line) {
            $item = WebsiteMenu::item($shop->id, (int) $line['menu_item_id']);

            if ($item === null) {
                $validator->errors()->add("items.{$i}.menu_item_id", 'That item isn\'t on this shop\'s website menu.');

                continue;
            }

            if (! $item->is_available) {
                $validator->errors()->add("items.{$i}.menu_item_id", $item->name.' is finished for today.');

                continue;
            }

            if ((int) $line['quantity'] > 999) {
                $validator->errors()->add("items.{$i}.quantity", 'Up to 999 of one item.');
            }

            try {
                $modifiers = FoodOrders::chosenModifiers($item, array_map('intval', (array) ($line['option_ids'] ?? [])));
            } catch (ValidationException $e) {
                $validator->errors()->add("items.{$i}.option_ids", collect($e->errors())->flatten()->first());

                continue;
            }

            $price = round((float) $item->price + array_sum(array_column($modifiers, 'price')), 2);

            if (abs((float) $line['unit_price'] - $price) > 0.004) {
                $validator->errors()->add("items.{$i}.unit_price", 'The price of '.$item->name.' with these choices is now Rs '.WebsiteMenu::money($price).'. Fetch the menu again.');
            }
        }
    }

    /**
     * The hosted order page's cart: [{menu_item_id | product_id, quantity, option_ids}],
     * priced here, never by the browser.
     *
     * @param  array{name?: mixed, phone?: mixed, address?: mixed, order_type?: mixed, note?: mixed, items?: mixed}  $input
     */
    public static function place(StoreConnection $connection, array $input): StoreOrder
    {
        $shop = Shop::findOrFail($connection->shop_id);
        $types = self::pageOrderTypes($shop);
        $type = (string) ($input['order_type'] ?? $types[0]);
        $phone = PhoneNumber::normalize((string) ($input['phone'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $address = trim((string) ($input['address'] ?? ''));
        $lines = is_array($input['items'] ?? null) ? array_values($input['items']) : [];

        $errors = array_filter([
            'name' => $name === '' || mb_strlen($name) > 120 ? 'Enter your name.' : null,
            'phone' => ! PhoneNumber::isPakistaniMobile($phone) ? 'Enter your mobile number, like 0300 1234567.' : null,
            'order_type' => ! in_array($type, $types, true) ? 'Choose delivery or takeaway.' : null,
            'address' => $type === FoodOrderType::Delivery->value && ($address === '' || mb_strlen($address) > 300) ? 'Enter the delivery address.' : null,
            'items' => $lines === [] || count($lines) > self::MAX_LINES ? 'Add something to your order.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $waiting = StoreOrder::withoutGlobalScopes()->where('store_connection_id', $connection->id)->where('customer_phone', $phone)->where('status', 'pending')->count();

        if ($waiting >= self::PENDING_PER_PHONE) {
            throw ValidationException::withMessages(['phone' => 'You already have orders waiting for the shop. Please wait for them, or call the shop.']);
        }

        $data = [
            'external_order_id' => 'web-'.Str::upper(Str::random(8)),
            'placed_at' => now()->toIso8601String(),
            'customer' => ['name' => mb_substr($name, 0, 120), 'phone' => $phone, 'address' => $type === FoodOrderType::Delivery->value ? mb_substr($address, 0, 300) : null],
            'payment' => ['method' => StoreOrder::COD],
            'order_type' => $type,
            'note' => filled($input['note'] ?? null) ? mb_substr(trim((string) $input['note']), 0, 300) : null,
            'items' => $shop->isFood() ? self::menuLines($shop, $lines) : self::productLines($connection, $lines),
        ];

        $validator = StoreOrders::validator($connection, $data);

        if ($validator->fails()) {
            throw ValidationException::withMessages(['items' => collect($validator->errors()->all())->first()]);
        }

        return StoreOrders::receive($connection, $validator->validated(), 'page_'.Str::lower(Str::random(20)));
    }

    /**
     * From the developer guide: shows the developer an order arriving and, once
     * the shop rejects it, the order.rejected event reaching their website. It
     * matches nothing, holds no stock and can't be accepted.
     */
    public static function sendTest(StoreConnection $connection): StoreOrder
    {
        if ($connection->removed_at !== null || $connection->sendsToKitchen()) {
            throw ValidationException::withMessages(['connection' => 'Test orders are for the shop\'s own website connection.']);
        }

        return DB::transaction(function () use ($connection) {
            $order = StoreOrders::receive($connection, [
                'external_order_id' => 'test-'.Str::upper(Str::random(8)),
                'placed_at' => now()->toIso8601String(),
                'customer' => ['name' => 'Test customer', 'phone' => null, 'address' => null],
                'payment' => ['method' => StoreOrder::PREPAID, 'amount_paid' => 0],
                'note' => 'A test order from the developer guide. Reject it: it can\'t be accepted.',
                'items' => [['external_sku' => 'TEST', 'name' => 'Test item', 'quantity' => 1, 'unit_price' => 0]],
            ], 'test_'.Str::lower(Str::random(20)));

            $order->forceFill(['is_test' => true])->save();

            return $order;
        });
    }

    /** @return list<string> */
    public static function pageOrderTypes(Shop $shop): array
    {
        // A shop with no menu takes the order for delivery, or for pickup from the shop.
        return $shop->isFood()
            ? array_map(fn (FoodOrderType $type) => $type->value, WebsiteMenu::orderTypes($shop))
            : [FoodOrderType::Delivery->value, FoodOrderType::Takeaway->value];
    }

    /**
     * What the hosted page offers: the website's menu (items available now), or
     * the connection's published products that are in stock, at the shop's price.
     *
     * @return list<array<string, mixed>>
     */
    public static function pageItems(StoreConnection $connection): array
    {
        $shop = Shop::findOrFail($connection->shop_id);

        if ($shop->isFood()) {
            return WebsiteMenu::items($shop->id)->where('is_available', true)->map(fn ($item) => [
                'id' => $item->id,
                'kind' => 'menu',
                'category' => $item->category?->name ?? 'Menu',
                'name' => $item->name,
                'price' => (float) $item->price,
                'max' => 99,
                'note' => $item->allergen_note,
                'groups' => $item->modifierGroups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name, 'min' => $g->min_choices, 'max' => $g->max_choices, 'options' => $g->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'price' => (float) $o->price])->values()->all()])->values()->all(),
            ])->values()->all();
        }

        $rows = StoreProduct::where('store_connection_id', $connection->id)->where('published', true)
            ->whereHas('product', fn ($product) => $product->publishableOnline())
            ->with(['product.mainCategory'])
            ->get()
            ->filter(fn (StoreProduct $row) => $row->isOnSale());
        $products = $rows->pluck('product');
        $available = StoreAvailability::for($connection, $products);
        $prices = Product::sellingPricesFor($products, \App\Support\BranchStock::onlinePool((int) $connection->shop_id));

        return $rows->filter(fn (StoreProduct $row) => ($available[$row->product_id] ?? 0) > 0 && isset($prices[$row->product_id]))
            ->sortBy(fn (StoreProduct $row) => $row->product->name)
            ->map(fn (StoreProduct $row) => [
                'id' => $row->product_id,
                'kind' => 'product',
                'category' => $row->product->typeLabel() ?: 'Products',
                'name' => $row->product->name,
                'price' => (float) $prices[$row->product_id],
                'max' => min(99, (int) $available[$row->product_id]),
                'note' => null,
                'groups' => [],
            ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    protected static function menuLines(Shop $shop, array $lines): array
    {
        return array_map(function ($line) use ($shop) {
            $item = WebsiteMenu::item($shop->id, (int) ($line['menu_item_id'] ?? 0))
                ?? throw ValidationException::withMessages(['items' => 'Something in your order is no longer on the menu. Please refresh.']);
            $optionIds = array_values(array_map('intval', (array) ($line['option_ids'] ?? [])));
            $modifiers = FoodOrders::chosenModifiers($item, $optionIds);

            return [
                'menu_item_id' => $item->id,
                'option_ids' => $optionIds,
                'name' => mb_substr(collect([$item->name, ...array_column($modifiers, 'name')])->implode(', '), 0, 255),
                'quantity' => max(1, min(99, (int) ($line['quantity'] ?? 1))),
                'unit_price' => round((float) $item->price + array_sum(array_column($modifiers, 'price')), 2),
            ];
        }, $lines);
    }

    /** @return list<array<string, mixed>> */
    protected static function productLines(StoreConnection $connection, array $lines): array
    {
        $offered = collect(self::pageItems($connection))->keyBy('id');

        return array_map(function ($line) use ($offered) {
            $product = $offered->get((int) ($line['product_id'] ?? 0))
                ?? throw ValidationException::withMessages(['items' => 'Something in your order is no longer available. Please refresh.']);
            $quantity = max(1, (int) ($line['quantity'] ?? 1));

            if ($quantity > $product['max']) {
                throw ValidationException::withMessages(['items' => 'Only '.$product['max'].' of '.$product['name'].' left.']);
            }

            return ['product_id' => $product['id'], 'name' => $product['name'], 'quantity' => $quantity, 'unit_price' => $product['price']];
        }, $lines);
    }
}
