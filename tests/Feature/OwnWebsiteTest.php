<?php

namespace Tests\Feature;

use App\Actions\MenuItems;
use App\Actions\PlatformOrders;
use App\Actions\StoreConnections;
use App\Actions\StoreOrders;
use App\Actions\WebsiteOrders;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderType;
use App\Enums\SaleSource;
use App\Enums\StoreOrderStatus;
use App\Http\Controllers\WebsiteOrderController;
use App\Models\Customer;
use App\Models\FoodOrder;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StoreApiToken;
use App\Models\StoreConnection;
use App\Models\StoreEvent;
use App\Models\StoreOrder;
use App\Models\User;
use App\Support\MenuEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * The shop's own website (docs/channel-api-v1.md, "Your own website"): the
 * menu in the API and its events, add-on choices on order lines, the public
 * feed, the hosted order page, the developer guide's share link and test
 * order, and "Get a Website" for every group but Education. The whole flow is
 * proved through the signed webhook: connection, order, staff accept, kitchen.
 */
class OwnWebsiteTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected StoreConnection $connection;

    protected string $token;

    protected string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->openRestaurant(attributes: ['online_store_enabled' => true]);
        $made = StoreConnections::create($this->shop->id, 'grill.example.pk', $this->owner->id);
        [$this->connection, $this->token, $this->secret] = [$made['connection'], $made['token'], $made['secret']];
        $this->connection->update(['callback_url' => 'https://grill.example.pk/hooks']);
    }

    protected function webhook(array $data, string $eventId = 'evt_1', ?StoreConnection $connection = null, ?string $secret = null): TestResponse
    {
        $body = json_encode(['type' => 'order.created', 'data' => $data]);
        $timestamp = now()->timestamp;

        return $this->call('POST', '/webhooks/channels/'.($connection ?? $this->connection)->public_id, [], [], [], $this->transformHeadersToServerVars([
            'Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-HOK-Event-Id' => $eventId, 'X-HOK-Timestamp' => (string) $timestamp,
            'X-HOK-Signature' => 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret ?? $this->secret),
        ]), $body);
    }

    /** Zinger, Large with extra cheese (600 + 200 + 100), twice; and fries. */
    protected function menuOrder(array $overrides = []): array
    {
        return array_replace([
            'external_order_id' => 'W-1001',
            'placed_at' => now()->toIso8601String(),
            'customer' => ['name' => 'Hina', 'phone' => '03001234567', 'address' => 'House 4, Street 9, DHA'],
            'payment' => ['method' => 'cod'],
            'order_type' => 'delivery',
            'shipping_amount' => '150.00',
            'items' => [
                ['menu_item_id' => $this->zinger->id, 'option_ids' => $this->optionIds('Large', 'Extra cheese'), 'name' => 'Zinger burger, Large, Extra cheese', 'quantity' => 2, 'unit_price' => '900.00'],
                ['menu_item_id' => $this->fries->id, 'name' => 'Fries', 'quantity' => 1, 'unit_price' => '250.00'],
            ],
        ], $overrides);
    }

    protected function api(string $path, ?string $token = null): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.($token ?? $this->token), 'Accept' => 'application/json'])->get('/api/channel/v1/'.$path);
    }

    public function test_a_signed_website_order_waits_for_staff_then_goes_to_the_kitchen_and_is_billed_when_it_leaves(): void
    {
        $this->webhook($this->menuOrder())->assertOk()->assertJsonPath('data.status', 'pending');
        $order = StoreOrder::sole();

        $this->assertTrue($order->to_kitchen, 'A food shop\'s menu order is for the kitchen.');
        $this->assertSame([$this->optionIds('Large', 'Extra cheese'), null], $order->items()->orderBy('id')->pluck('option_ids')->all());

        try {
            StoreOrders::accept($order, [], 0, null, 0, $this->owner->id);
            $this->fail('A kitchen order became a sale straight away.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('kitchen', $e->errors()['order'][0]);
        }

        // Staff accept it on the order's own page.
        Volt::test('online-orders.show', ['order' => $order])->call('acceptToKitchen')->assertHasNoErrors();

        $food = FoodOrder::sole();
        $this->assertSame([FoodOrderType::Delivery, $order->id, 150.0], [$food->order_type, $food->store_order_id, (float) $food->delivery_charge]);
        $lines = $food->items()->orderBy('id')->get();
        $this->assertSame([900.0, 250.0], $lines->pluck('unit_price')->map(fn ($p) => (float) $p)->all(), 'Priced by the shop\'s menu, add-ons included.');
        $this->assertSame(['Large', 'Extra cheese'], array_column($lines[0]->modifiers, 'name'), 'The website\'s choices, not a kitchen note.');
        $this->assertNull($lines[0]->note);
        $this->assertSame([FoodItemStatus::Sent, FoodItemStatus::Sent], $lines->pluck('status')->all());
        $this->assertSame(StoreOrderStatus::Accepted, $order->fresh()->status);
        $this->assertTrue(StoreEvent::where('type', 'order.accepted')->exists());

        PlatformOrders::prepared($order->fresh());
        $this->assertTrue(StoreEvent::where('type', 'order.prepared')->exists());

        $sale = PlatformOrders::pickedUp($order->fresh(), $this->owner->id);
        // 2 × 900 + 250 + the website's 150 delivery charge, cash a rider collects.
        $this->assertSame([SaleSource::Online, 2200.0, 2200.0], [$sale->source, (float) $sale->total, $sale->amountDue()]);
        $this->assertTrue(StoreEvent::where('type', 'order.picked_up')->exists());
    }

    public function test_a_takeaway_order_goes_to_the_kitchen_as_takeaway_and_is_paid_when_collected(): void
    {
        $this->webhook($this->menuOrder(['order_type' => 'takeaway', 'customer' => ['name' => 'Ali', 'phone' => '03211234567'], 'shipping_amount' => null]))->assertOk();
        $food = PlatformOrders::accept(StoreOrder::sole(), $this->owner->id);

        $this->assertSame(FoodOrderType::Takeaway, $food->order_type);
        $sale = PlatformOrders::pickedUp(StoreOrder::sole(), $this->owner->id);
        $this->assertSame([2050.0, 0.0], [(float) $sale->total, $sale->amountDue()], 'Paid in cash at the counter.');
    }

    public function test_menu_lines_are_checked_as_staff_would_check_them(): void
    {
        $line = fn (array $over) => $this->menuOrder(['items' => [array_replace(['menu_item_id' => $this->zinger->id, 'option_ids' => [$this->regular()], 'name' => 'Zinger', 'quantity' => 1, 'unit_price' => '600.00'], $over)]]);

        $this->webhook($line(['option_ids' => []]))->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items.0.option_ids'][0], 'Choose a size'));
        $this->webhook($line(['option_ids' => $this->optionIds('Regular', 'Large')]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['items.0.option_ids']]]);
        $this->webhook($line(['unit_price' => '500.00']))->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items.0.unit_price'][0], 'Rs 600.00'));
        $this->webhook($this->menuOrder(['items' => [['menu_item_id' => $this->fries->id, 'option_ids' => $this->optionIds('Large'), 'name' => 'Fries', 'quantity' => 1, 'unit_price' => '450.00']]]))->assertStatus(422);
        $this->webhook($this->menuOrder(['items' => [...$this->menuOrder()['items'], ['product_id' => $this->drink->id, 'name' => 'Drink', 'quantity' => 1, 'unit_price' => '100.00']]]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['items']]]);
        $this->webhook($this->menuOrder(['customer' => ['name' => 'Hina', 'phone' => '03001234567']]))->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['customer.address']]]);
        $this->webhook($this->menuOrder(['order_type' => 'dine_in']))->assertStatus(422);

        MenuItems::setAvailable($this->fries, false);
        $this->webhook($this->menuOrder())->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items.1.menu_item_id'][0], 'finished for today'));
        MenuItems::setAvailable($this->fries, true);
        MenuItems::setOnWebsite($this->fries->fresh(), false);
        $this->webhook($this->menuOrder())->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items.1.menu_item_id'][0], 'website menu'));

        $this->assertSame(0, StoreOrder::count(), 'Nothing invalid is stored.');

        // The same order sent again after a price change is the one already held.
        MenuItems::setOnWebsite($this->fries->fresh(), true);
        $this->webhook($this->menuOrder())->assertOk();
        MenuItems::save($this->shop->id, ['name' => 'Fries', 'price' => 300, 'menu_category_id' => $this->fries->menu_category_id], $this->fries->fresh());
        $this->webhook($this->menuOrder())->assertOk();
        $this->assertSame(1, StoreOrder::count());
    }

    public function test_menu_ids_are_for_a_food_shops_own_website_only(): void
    {
        $kitchen = StoreConnections::createForKitchen($this->shop->id, 'Delivery app', $this->owner->id);
        $this->shop->update(['business_addons' => null]);
        $this->webhook($this->menuOrder(), 'evt_k', $kitchen['connection'], $kitchen['secret'])->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items'][0], 'external_sku'));

        $retail = Shop::create(['name' => 'Phone Hub', 'business_category' => 'mobile_electronics', 'online_store_enabled' => true]);
        $made = StoreConnections::create($retail->id, 'hub.pk', null);
        $this->webhook($this->menuOrder(), 'evt_r', $made['connection'], $made['secret'])->assertStatus(422)->assertJsonPath('error.fields', fn ($f) => str_contains($f['items'][0], 'no menu'));
    }

    public function test_get_menu_lists_what_the_website_shows_with_add_ons_deals_and_availability(): void
    {
        MenuItems::setAvailable($this->fries, false);
        $hidden = MenuItems::save($this->shop->id, ['name' => 'Staff meal', 'price' => 100]);
        MenuItems::setOnWebsite($hidden, false);

        $menu = $this->api('menu')->assertOk()->json('data');
        $items = collect($menu['items'])->keyBy('name');

        $this->assertSame(['Deal 1', 'Fries', 'Zinger burger'], $items->keys()->sort()->values()->all(), 'Hidden items are left out.');
        $this->assertFalse($items['Fries']['available'], 'Finished for today is sent as unavailable.');
        $this->assertSame(['menu_item_id' => $this->zinger->id, 'name' => 'Zinger burger', 'quantity' => 2], $items['Deal 1']['deal_items'][0]);
        $this->assertSame(['Size', 'Extras'], array_column($items['Zinger burger']['option_groups'], 'name'));
        $this->assertSame([1, 1], [$items['Zinger burger']['option_groups'][0]['min_choices'], $items['Zinger burger']['option_groups'][0]['max_choices']]);
        $this->assertSame('200.00', $items['Zinger burger']['option_groups'][0]['options'][1]['price']);
        $this->assertSame(['delivery', 'takeaway'], $menu['order_types']);
        $this->assertContains('menu:read', StoreApiToken::SCOPES);

        $before = $menu['version'];
        MenuItems::setAvailable($this->fries->fresh(), true);
        $this->assertNotSame($before, $this->api('menu')->json('data.version'));

        // A token without the scope can't read it.
        StoreApiToken::query()->update(['scopes' => ['catalog:read']]);
        $this->api('menu')->assertStatus(403)->assertJsonPath('error.code', 'insufficient_scope');
    }

    public function test_menu_changes_reach_the_website_as_signed_events_and_a_burst_of_edits_sends_one(): void
    {
        MenuItems::setAvailable($this->fries, false);
        $this->assertEquals(['menu_item_id' => $this->fries->id, 'available' => false], StoreEvent::where('type', MenuEvents::AVAILABILITY)->sole()->data);

        MenuItems::save($this->shop->id, ['name' => 'Fries', 'price' => 280, 'menu_category_id' => $this->fries->menu_category_id], $this->fries->fresh());
        MenuItems::saveCategory($this->shop->id, 'Burgers & Wraps', null, $this->fries->category);
        \App\Actions\ModifierGroups::save($this->shop->id, 'Size', 1, 1, [['id' => $this->optionIds('Regular')[0], 'name' => 'Regular', 'price' => 0], ['id' => $this->optionIds('Large')[0], 'name' => 'Large', 'price' => 250]], $this->size);
        $this->assertSame(1, StoreEvent::where('type', MenuEvents::UPDATED)->count(), 'Still waiting to be sent: one is enough.');

        StoreEvent::query()->update(['delivered_at' => now()]);
        MenuItems::setOnWebsite($this->deal, false);
        $this->assertSame(2, StoreEvent::where('type', MenuEvents::UPDATED)->count());

        // A hidden item running out isn't news to the website.
        MenuItems::setAvailable($this->deal->fresh(), false);
        $this->assertSame(1, StoreEvent::where('type', MenuEvents::AVAILABILITY)->count());

        // A delivery app's connection and a paused one hear nothing.
        StoreConnections::createForKitchen($this->shop->id, 'Delivery app', $this->owner->id)['connection']->update(['callback_url' => 'https://app.example.pk/h']);
        StoreConnections::pause($this->connection);
        MenuItems::setAvailable($this->zinger, false);
        $this->assertSame(1, StoreEvent::where('type', MenuEvents::AVAILABILITY)->count());
    }

    public function test_the_public_feed_is_read_only_cached_open_to_any_site_and_rate_limited(): void
    {
        $this->webhook($this->menuOrder())->assertOk();

        $this->get('/feed/v1/pub_nothing/menu.json')->assertNotFound();
        $key = StoreConnections::setFeed($this->connection, true)->feed_key;
        $this->assertStringStartsWith('pub_', $key);

        $menu = $this->get("/feed/v1/{$key}/menu.json")->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Cache-Control', 'max-age=60, public');
        $this->assertSame($this->api('menu')->json('data'), $menu->json('data'), 'The same menu as GET /menu.');

        StoreConnections::publish($this->connection, collect([$this->drink]));
        Cache::flush();
        $catalog = $this->get("/feed/v1/{$key}/catalog.json")->assertOk()->json('data.products');
        $this->assertSame([['Cold drink', '100.00', 24]], array_map(fn ($p) => [$p['name'], $p['price'], $p['available']], $catalog));

        // Nothing about customers or orders, and no way in to the API or the inbox.
        foreach (['menu.json', 'catalog.json'] as $file) {
            $body = $this->get("/feed/v1/{$key}/{$file}")->getContent();
            $this->assertStringNotContainsString('03001234567', $body);
            $this->assertStringNotContainsString('Hina', $body);
        }
        $this->post("/feed/v1/{$key}/menu.json", ['external_order_id' => 'X'])->assertStatus(405);
        $this->api('me', $key)->assertStatus(401);
        $this->assertSame(1, StoreOrder::count());

        // Cached: a change shows within the minute, not at once.
        MenuItems::setAvailable($this->fries, false);
        $this->assertTrue(collect($this->get("/feed/v1/{$key}/menu.json")->json('data.items'))->firstWhere('name', 'Fries')['available']);

        // About 60 calls a minute per visitor.
        for ($i = 0; $i < 56; $i++) {
            $this->get("/feed/v1/{$key}/menu.json");
        }
        $this->get("/feed/v1/{$key}/menu.json")->assertStatus(429);

        // A new key retires the old one; pausing closes the feed.
        $this->app['cache']->store()->flush();
        $newKey = StoreConnections::newFeedKey($this->connection->fresh())->feed_key;
        $this->get("/feed/v1/{$key}/menu.json")->assertNotFound();
        StoreConnections::pause($this->connection->fresh());
        $this->get("/feed/v1/{$newKey}/menu.json")->assertNotFound();
    }

    public function test_the_hosted_order_page_takes_a_cash_order_into_the_inbox_and_keeps_bots_out(): void
    {
        $key = StoreConnections::setFeed($this->connection, true)->feed_key;
        $this->get("/w/{$key}")->assertNotFound();
        StoreConnections::setOrderPage($this->connection->fresh(), true);

        $page = $this->get("/w/{$key}")->assertOk()->assertSee('Zinger burger')->assertSee('Order online');
        $this->assertStringContainsString('frame-ancestors *', $page->headers->get('Content-Security-Policy'));
        $this->assertFalse($page->headers->has('X-Frame-Options'), 'Any website may embed it.');

        $issued = now()->timestamp - 10;
        $post = fn (array $over = []) => $this->postJson("/w/{$key}/order", array_replace([
            'name' => 'Sana', 'phone' => '0333 1234567', 'address' => 'Flat 2, Gulberg', 'order_type' => 'delivery',
            'issued' => $issued, 'signature' => WebsiteOrderController::sign($key, $issued),
            'items' => [['menu_item_id' => $this->zinger->id, 'quantity' => 1, 'option_ids' => $this->optionIds('Large'), 'unit_price' => 1]],
        ], $over));

        $post(['company' => 'Acme'])->assertStatus(422);
        $post(['issued' => now()->timestamp, 'signature' => WebsiteOrderController::sign($key, now()->timestamp)])->assertStatus(422);
        $post(['signature' => 'forged'])->assertStatus(422);
        $post(['items' => [['menu_item_id' => $this->zinger->id, 'quantity' => 1]]])->assertStatus(422)->assertJsonPath('message', 'Choose a size for Zinger burger.');
        $this->assertSame(0, StoreOrder::count());

        $post()->assertOk()->assertJsonPath('ok', true);
        $order = StoreOrder::sole();
        $this->assertSame(['923331234567', 'cod', true], [$order->customer_phone, $order->payment_method, $order->to_kitchen]);
        $this->assertSame([800.0], $order->items()->pluck('unit_price')->map(fn ($p) => (float) $p)->all(), 'Priced here, whatever the browser said.');

        // Three waiting per phone; the shop can always call.
        $post()->assertOk();
        $post()->assertOk();
        $post()->assertStatus(422)->assertJsonPath('field', 'phone');

        $food = PlatformOrders::accept($order, $this->owner->id);
        $this->assertSame(['Large'], array_column($food->items()->sole()->modifiers, 'name'));
    }

    public function test_a_shop_with_no_menu_gets_the_hosted_page_for_its_published_products(): void
    {
        $shop = Shop::create(['name' => 'Phone Hub', 'business_category' => 'mobile_electronics', 'online_store_enabled' => true]);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true, 'password' => Hash::make('secret')]);
        $this->actingAs($owner);
        $charger = Product::create(['shop_id' => $shop->id, 'type' => 'accessory', 'name' => 'Charger 20W', 'unit' => 'piece', 'price' => 2500, 'cost_price' => 1800, 'stock_quantity' => 0, 'details' => ['category' => 'Chargers']]);
        \App\Actions\CreateStockIn::handle([['product_id' => $charger->id, 'quantity' => 2, 'cost_price' => 1800, 'selling_price' => 2500]], null, 'paid', null, '2026-11-01', null, $owner->id);
        $connection = StoreConnections::create($shop->id, 'hub.pk', $owner->id)['connection'];
        StoreConnections::publish($connection, collect([$charger->fresh()]));
        $key = StoreConnections::setFeed($connection, true)->feed_key;
        StoreConnections::setOrderPage($connection->fresh(), true);
        auth()->logout();

        $this->get("/w/{$key}")->assertOk()->assertSee('Charger 20W')->assertSee('Pick up from the shop');
        $issued = now()->timestamp - 10;
        $post = fn (int $quantity) => $this->postJson("/w/{$key}/order", ['name' => 'Usman', 'phone' => '03451234567', 'order_type' => 'takeaway', 'issued' => $issued, 'signature' => WebsiteOrderController::sign($key, $issued), 'items' => [['product_id' => $charger->id, 'quantity' => $quantity]]]);

        $post(3)->assertStatus(422)->assertJsonPath('message', 'Only 2 of Charger 20W left.');
        $post(2)->assertOk();
        $order = StoreOrder::withoutGlobalScopes()->sole();
        $this->assertSame([false, 'takeaway', $charger->id], [$order->to_kitchen, $order->order_type, $order->items()->withoutGlobalScopes()->sole()->product_id]);
    }

    public function test_the_developer_guide_link_shows_no_secrets_and_its_test_order_can_only_be_rejected(): void
    {
        $this->get('/developers/website/'.str_repeat('a', 40))->assertNotFound();
        $token = StoreConnections::shareGuide($this->connection)->guide_token;

        $page = $this->get("/developers/website/{$token}")->assertOk()->assertSee($this->connection->public_id)->assertSee('Send a test order')->assertSee('/menu');
        $this->assertStringNotContainsString($this->token, $page->getContent());
        $this->assertStringNotContainsString($this->secret, $page->getContent());
        $page->assertSee('hasn\'t turned the public feed on', false);

        $this->postJson("/developers/website/{$token}/test-order")->assertOk()->assertJsonPath('ok', true);
        $order = StoreOrder::sole();
        $this->assertTrue($order->is_test);
        $this->assertSame([null], $order->items()->pluck('product_id')->all(), 'Matches nothing and holds no stock.');

        try {
            StoreOrders::accept($order, [], 0, null, 0, $this->owner->id);
            $this->fail('A test order was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('test order', $e->errors()['order'][0]);
        }

        StoreOrders::reject($order, 'Test', $this->owner->id);
        $this->assertTrue(StoreEvent::where('type', 'order.rejected')->exists(), 'The developer sees order.rejected arrive.');

        StoreConnections::stopGuide($this->connection->fresh());
        $this->get("/developers/website/{$token}")->assertNotFound();
    }

    public function test_the_owner_runs_it_all_from_the_online_store_screen_and_the_menu(): void
    {
        StoreConnections::createForKitchen($this->shop->id, 'Delivery app', $this->owner->id);

        Volt::test('settings.online-store')
            ->assertSee('grill.example.pk')->assertDontSee('Delivery app')
            ->call('turnOnFeed')->assertSee('/feed/v1/pub_')
            ->call('setOrderPage', true)->assertSee('/w/pub_')
            ->call('shareGuide')->assertSee('/developers/website/')
            ->call('sendTestOrder')->assertHasNoErrors();
        $this->assertSame(1, StoreOrder::where('is_test', true)->count());

        Volt::test('menu.index')->assertSee('On website')->call('toggleWebsite', $this->fries->id);
        $this->assertTrue($this->fries->fresh()->hidden_from_website);
    }

    public function test_get_a_website_is_offered_to_every_group_but_education_with_food_goals_for_food(): void
    {
        $this->get(route('website-requests.index'))->assertOk()->assertSee('Show my menu and take orders on the site')->assertDontSee('Show my products, customers order on WhatsApp');

        Volt::test('website-requests.index')
            ->set('about', 'A family grill in DHA with burgers, BBQ and deals.')
            ->set('goal', 'menu_ordering')->set('products', '40')->set('phone', '03001234567')
            ->call('submit')->assertHasNoErrors();
        $this->assertStringContainsString('Show my menu and take orders on the site', \App\Models\SupportTicket::sole()->messages()->first()->body);

        foreach (['mobile_electronics', 'pharmacy', 'salon', 'wholesaler'] as $category) {
            $this->assertTrue(Shop::make(['business_category' => $category])->usesTool(\App\Enums\OnlineTool::WebsiteRequests), $category);
        }
        foreach (['school', 'college', 'academy'] as $category) {
            $this->assertFalse(Shop::make(['business_category' => $category])->usesTool(\App\Enums\OnlineTool::WebsiteRequests), $category);
        }
        $this->assertFalse(Shop::make(['business_category' => 'mobile_electronics'])->usesTool(\App\Enums\OnlineTool::Marketplace), 'Only the request is widened.');
    }
}
