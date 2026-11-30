<?php

namespace Tests\Feature;

use App\Actions\CourierSettlements;
use App\Actions\PlatformOrders;
use App\Actions\StoreConnections;
use App\Actions\StoreOrders;
use App\Enums\CourierKey;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderType;
use App\Enums\LimitKey;
use App\Enums\SaleSource;
use App\Enums\StoreDriver;
use App\Enums\StoreOrderStatus;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Shipment;
use App\Models\StoreConnection;
use App\Models\StoreEvent;
use App\Models\StoreMenuMapping;
use App\Models\StoreOrder;
use App\Services\Billing\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * Delivery-platform orders into the kitchen (Food P2), proved end to end
 * through the Channel API v1 webhook: the same signed inbox every store
 * order arrives by, then the kitchen, then the bill on pickup. foodpanda's
 * marketplace path is exercised with its driver and no API call.
 */
class PlatformOrdersTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected StoreConnection $connection;

    protected string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
        $made = StoreConnections::createForKitchen($this->shop->id, 'Website orders', $this->owner->id);
        $this->connection = $made['connection'];
        $this->secret = $made['secret'];
        $this->connection->update(['callback_url' => 'https://grill.example.pk/hooks']);
    }

    protected function webhook(array $data, string $eventId = 'evt_1'): TestResponse
    {
        $body = json_encode(['type' => 'order.created', 'data' => $data]);
        $timestamp = now()->timestamp;

        return $this->call('POST', '/webhooks/channels/'.$this->connection->public_id, [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-HOK-Event-Id' => $eventId, 'X-HOK-Timestamp' => (string) $timestamp,
            'X-HOK-Signature' => 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $this->secret),
        ]), $body);
    }

    protected function orderData(array $overrides = []): array
    {
        return array_replace([
            'external_order_id' => 'W-1001',
            'placed_at' => now()->toIso8601String(),
            'customer' => ['name' => 'Hina', 'phone' => '03001234567', 'address' => 'House 4, Street 9, DHA'],
            'payment' => ['method' => 'cod'],
            'shipping_amount' => '150.00',
            'items' => [
                ['external_sku' => 'ZNG', 'name' => 'Zinger', 'quantity' => 2, 'unit_price' => '650.00'],
                ['external_sku' => 'FRY', 'name' => 'Fries', 'quantity' => 1, 'unit_price' => '250.00'],
            ],
        ], $overrides);
    }

    public function test_an_order_through_channel_api_v1_waits_with_a_countdown_and_unmatched_items(): void
    {
        $this->webhook($this->orderData())->assertOk();
        $order = StoreOrder::sole();

        $this->assertSame(StoreOrderStatus::Pending, $order->status);
        $this->assertSame(480, PlatformOrders::secondsLeft($order), 'Eight minutes to accept by default.');
        $this->assertSame([null, null], $order->items()->pluck('menu_item_id')->all());

        try {
            PlatformOrders::accept($order, $this->owner->id);
            $this->fail('Accepted with unmatched items.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Choose the menu item for "Zinger"', $e->errors()['lines'][0]);
        }
    }

    public function test_matched_items_are_remembered_and_accepting_sends_a_delivery_order_to_the_kitchen_at_the_platforms_prices(): void
    {
        $this->webhook($this->orderData())->assertOk();
        $order = StoreOrder::sole();
        PlatformOrders::mapItem($order->items()->where('external_sku', 'ZNG')->sole(), $this->zinger->id);
        PlatformOrders::mapItem($order->items()->where('external_sku', 'FRY')->sole(), $this->fries->id);

        $food = PlatformOrders::accept($order->fresh(), $this->owner->id);

        $this->assertSame([FoodOrderType::Delivery, $order->id], [$food->order_type, $food->store_order_id]);
        $this->assertSame([650.0, 250.0], $food->items()->orderBy('id')->pluck('unit_price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame([FoodItemStatus::Sent, FoodItemStatus::Sent], $food->items()->pluck('status')->all(), 'Straight to the kitchen.');
        $this->assertSame(['accepted', StoreOrderStatus::Accepted], [$order->fresh()->platform_status, $order->fresh()->status]);
        $this->assertTrue(StoreEvent::where('type', 'order.accepted')->exists(), 'The website hears it, as for any store order.');

        // The next order matches by itself.
        $this->webhook($this->orderData(['external_order_id' => 'W-1002']), 'evt_2')->assertOk();
        $this->assertSame([$this->zinger->id, $this->fries->id], StoreOrder::where('external_order_id', 'W-1002')->sole()->items()->orderBy('id')->pluck('menu_item_id')->all());
        $this->assertSame(2, StoreMenuMapping::count());
    }

    public function test_picked_up_bills_it_as_the_platforms_sale_and_a_cash_order_goes_with_the_shops_rider(): void
    {
        $order = $this->acceptedOrder();
        $sale = PlatformOrders::pickedUp($order, $this->owner->id);

        // 2 × 650 + 250 + the website's own 150 delivery charge, unpaid until the rider brings the cash.
        $this->assertSame([SaleSource::Online, 1700.0, 1700.0], [$sale->source, (float) $sale->total, $sale->amountDue()]);
        $this->assertSame(['picked_up', $sale->id], [$order->fresh()->platform_status, $order->fresh()->sale_id]);
        $this->assertSame(0, Shipment::count(), 'Not a marketplace: the shop\'s own rider takes it from Riders.');

        $rider = \App\Actions\RiderDeliveries::dispatch($sale, $this->asif->id, $this->owner->id);
        $this->assertSame(1700.0, (float) $rider->cod_amount);
    }

    public function test_a_prepaid_website_order_is_paid_into_the_connections_account(): void
    {
        $this->connection->update(['shop_account_id' => $this->meezan->id]);
        $order = $this->acceptedOrder(['payment' => ['method' => 'prepaid', 'amount_paid' => '1700.00']]);
        $sale = PlatformOrders::pickedUp($order, $this->owner->id);

        $this->assertSame([0.0, $this->meezan->id], [$sale->amountDue(), $sale->payments()->first()->shop_account_id]);
    }

    public function test_auto_accept_takes_a_fully_matched_order_into_the_kitchen_on_arrival(): void
    {
        StoreConnections::updateKitchenSettings($this->connection, true, 5);
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $this->connection->id, 'external_sku' => 'ZNG', 'menu_item_id' => $this->zinger->id]);
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $this->connection->id, 'external_sku' => 'FRY', 'menu_item_id' => $this->fries->id]);

        $this->webhook($this->orderData())->assertOk();

        $this->assertSame(StoreOrderStatus::Accepted, StoreOrder::sole()->status);
        $this->assertSame(1, FoodOrder::count());
    }

    public function test_rejecting_tells_the_website_and_the_normal_accept_refuses_a_kitchen_order(): void
    {
        $this->webhook($this->orderData())->assertOk();
        $order = StoreOrder::sole();

        try {
            StoreOrders::accept($order, [], 0, null, 0, $this->owner->id);
            $this->fail('A kitchen order was accepted as a plain sale.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('accept it from Platform Orders', $e->errors()['order'][0]);
        }

        PlatformOrders::reject($order, 'Item finished', $this->owner->id);
        $this->assertSame([StoreOrderStatus::Rejected, 'rejected'], [$order->fresh()->status, $order->fresh()->platform_status]);
        $this->assertTrue(StoreEvent::where('type', 'order.rejected')->exists());
    }

    public function test_a_foodpanda_order_is_a_marketplace_sale_held_until_its_payout_and_nothing_calls_foodpanda(): void
    {
        $panda = StoreConnection::create(['shop_id' => $this->shop->id, 'public_id' => 'chn_panda', 'driver' => StoreDriver::Foodpanda, 'name' => 'foodpanda', 'signing_secret' => 's', 'to_kitchen' => true]);
        $order = StoreOrders::receiveMapped($panda, $this->orderData(['external_order_id' => 'FP-77', 'payment' => ['method' => 'prepaid', 'amount_paid' => '1550.00']]), 'fp_1');
        foreach ($order->items as $item) {
            PlatformOrders::mapItem($item, $item->external_sku === 'ZNG' ? $this->zinger->id : $this->fries->id);
        }
        $food = PlatformOrders::accept($order->fresh(), $this->owner->id);
        $this->assertSame(0.0, (float) $food->delivery_charge, 'foodpanda keeps its delivery fee.');

        $sale = PlatformOrders::pickedUp($order->fresh(), $this->owner->id);

        $this->assertSame([SaleSource::Foodpanda, 1550.0], [$sale->source, (float) $sale->total]);
        $parcel = Shipment::sole();
        $this->assertSame([CourierKey::Foodpanda, true, 1550.0], [$parcel->courier, (bool) $parcel->cod_tracked, (float) $parcel->cod_amount]);
        $this->assertSame(0, StoreEvent::where('store_connection_id', $panda->id)->count(), 'No partnership: nothing is sent.');

        $parcel->update(['status' => \App\Enums\ShipmentStatus::Delivered, 'delivered_at' => now()]);
        CourierSettlements::record($this->shop, CourierKey::Foodpanda, [['shipment_id' => $parcel->id, 'cod_collected' => 1550, 'courier_charge' => 310]], ['settlement_date' => '2026-11-10', 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id], $this->owner->id);
        $this->assertSame(0.0, $sale->fresh()->amountDue());
    }

    public function test_a_platform_order_without_the_customers_details_is_still_billed_on_pickup(): void
    {
        $panda = StoreConnection::create(['shop_id' => $this->shop->id, 'public_id' => 'chn_panda2', 'driver' => StoreDriver::Foodpanda, 'name' => 'foodpanda', 'signing_secret' => 's', 'to_kitchen' => true]);
        $order = StoreOrders::receiveMapped($panda, ['external_order_id' => 'FP-9', 'placed_at' => now()->toIso8601String(), 'payment' => ['method' => 'prepaid', 'amount_paid' => '250'], 'items' => [['external_sku' => 'FRY', 'name' => 'Fries', 'quantity' => 1, 'unit_price' => '250']]], 'fp9');
        PlatformOrders::mapItem($order->items()->sole(), $this->fries->id);
        PlatformOrders::accept($order->fresh(), $this->owner->id);

        $this->assertSame(250.0, (float) PlatformOrders::pickedUp($order->fresh(), $this->owner->id)->total);
    }

    public function test_a_food_shop_is_exempt_from_the_online_orders_limit(): void
    {
        PlatformOrders::pickedUp($this->acceptedOrder(), $this->owner->id);

        $this->assertSame(0, app(Entitlements::class)->usage($this->shop->fresh(), LimitKey::OnlineOrdersPerMonth));
    }

    public function test_a_non_food_shop_cant_make_a_kitchen_connection(): void
    {
        $store = \App\Models\Shop::create(['name' => 'Phone shop', 'business_category' => 'mobile_electronics']);

        $this->expectException(ValidationException::class);
        StoreConnections::createForKitchen($store->id, 'x', null);
    }

    protected function acceptedOrder(array $overrides = []): StoreOrder
    {
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $this->connection->id, 'external_sku' => 'ZNG', 'menu_item_id' => $this->zinger->id]);
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $this->connection->id, 'external_sku' => 'FRY', 'menu_item_id' => $this->fries->id]);
        $this->webhook($this->orderData($overrides))->assertOk();
        $order = StoreOrder::sole();
        PlatformOrders::accept($order, $this->owner->id);

        return $order->fresh();
    }
}
