<?php

namespace Tests\Feature;

use App\Actions\CancelPurchaseOrder;
use App\Actions\CateringEvents;
use App\Actions\PurchaseSuggestions;
use App\Actions\Recipes;
use App\Actions\SalesOrders;
use App\Actions\SavePurchaseOrder;
use App\Actions\WorkOrders;
use App\Enums\BusinessCategory;
use App\Enums\RecipeOwner;
use App\Enums\SharedTool;
use App\Enums\TypeModule;
use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Shop;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\Concerns\FoodFixtures;
use Tests\Concerns\PurchaseSuggestionFixtures;
use Tests\TestCase;

/**
 * Purchase suggestions (SharedTool::PurchaseSuggestions): which sub-types have
 * them, the reorder rule (level, default threshold, 0), what's on order, the
 * three kinds of order demand (booked sales orders, confirmed catering
 * events, open work orders), the vendor each groups under, setting the level,
 * and ordering through the usual purchase order form.
 */
class PurchaseSuggestionsTest extends TestCase
{
    use CompanyFixtures, FoodFixtures, PurchaseSuggestionFixtures, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_wholesale_trades_bakeries_caterers_and_manufacturers_have_the_list(): void
    {
        $with = [BusinessCategory::Wholesaler, BusinessCategory::Trader, BusinessCategory::Distributor, BusinessCategory::Bakery, BusinessCategory::Catering, BusinessCategory::Manufacturer];

        foreach (BusinessCategory::cases() as $category) {
            $this->assertSame(in_array($category, $with, true), in_array(SharedTool::PurchaseSuggestions, $category->sharedTools(), true), $category->value);
            $this->assertNotContains(SharedTool::PurchaseSuggestions, $category->optionalSharedTools(), $category->value);
        }

        // Enquiries stay exactly where Stage 1 put them.
        $this->assertSame([SharedTool::Enquiries, SharedTool::PurchaseSuggestions, SharedTool::StaffLeave], BusinessCategory::Manufacturer->sharedTools());
        $this->assertSame([SharedTool::PurchaseSuggestions, SharedTool::StaffLeave], BusinessCategory::Wholesaler->sharedTools());
        $this->assertFalse((new Shop(['business_category' => 'wholesaler']))->usesTool(SharedTool::Enquiries));
    }

    public static function screenAccess(): array
    {
        return [
            'wholesaler' => ['wholesaler', true],
            'trader' => ['trader', true],
            'distributor' => ['distributor', true],
            'bakery' => ['bakery', true],
            'caterer' => ['catering', true],
            'manufacturer' => ['manufacturer', true],
            'importer' => ['trading_company', false],
            'agency' => ['agency', false],
            'restaurant' => ['restaurant', false],
            'kiryana' => ['kiryana', false],
            'school' => ['school', false],
        ];
    }

    /** @dataProvider screenAccess */
    public function test_the_screen_and_its_menu_link_follow_the_sub_type(string $category, bool $opens): void
    {
        $this->openShop($category);

        // 403 where the shop has no Products & stock at all (it can switch that on), 404 where the tool isn't its trade's.
        $closed = $this->shop->fresh()->showsModule(TypeModule::Stock) ? 404 : 403;
        $this->get(route('purchase-suggestions.index'))->assertStatus($opens ? 200 : $closed);
        $dashboard = $this->get(route('dashboard'))->assertOk();
        $opens ? $dashboard->assertSee(route('purchase-suggestions.index'), false) : $dashboard->assertDontSee(route('purchase-suggestions.index'), false);
    }

    public function test_staff_need_stock_in_or_purchase_orders_to_open_it(): void
    {
        $this->openShop('wholesaler');
        $role = fn (array $permissions) => User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => \App\Models\Role::create(['shop_id' => $this->shop->id, 'name' => 'R'.uniqid(), 'permissions' => $permissions])->id]);

        $this->actingAs($role(['sales']))->get(route('purchase-suggestions.index'))->assertForbidden();
        $this->actingAs($role(['stock-ins']))->get(route('purchase-suggestions.index'))->assertOk();
        $this->actingAs($role(['purchase-orders']))->get(route('purchase-suggestions.index'))->assertOk();
    }

    public function test_stock_at_or_below_the_level_is_topped_up_to_twice_it(): void
    {
        $this->openShop('wholesaler');
        $metro = $this->supplier('Metro');

        $five = $this->bought('Ghee 1kg', 5, $metro);                 // no level: the threshold of 5
        $six = $this->bought('Oil 5L', 6, $metro);                    // above the threshold
        $out = $this->bought('Rice 25kg', 0);                          // never bought: no stock, no vendor
        $levelled = $this->bought('Sugar 50kg', 15, $metro, 100, ['reorder_level' => 20]);
        $quiet = $this->bought('Salt 1kg', 0, null, 100, ['reorder_level' => 0]);  // 0: only for orders
        $archived = $this->bought('Old soap', 0, null, 100, ['archived_at' => now()]);

        $rows = $this->suggestions();

        $this->assertSame([$five->id, $levelled->id, $out->id], array_keys($rows), 'Metro first, by name; no vendor last');
        $this->assertSame(5, $rows[$five->id]->suggested);
        $this->assertFalse($rows[$five->id]->levelIsSet);
        $this->assertSame(10, $rows[$out->id]->suggested);
        $this->assertNull($rows[$out->id]->vendor);
        $this->assertSame(25, $rows[$levelled->id]->suggested);
        $this->assertTrue($rows[$levelled->id]->levelIsSet);
        $this->assertSame(2500.0, $rows[$levelled->id]->estimate(), 'At the last Stock In cost');
        $this->assertArrayNotHasKey($six->id, $rows);
        $this->assertArrayNotHasKey($quiet->id, $rows);
        $this->assertArrayNotHasKey($archived->id, $rows);
    }

    public function test_measured_products_keep_their_decimals_and_pieces_are_rounded_up(): void
    {
        $this->openShop('wholesaler', ['measured_units_enabled' => true]);
        $loose = $this->bought('Loose daal', 2.5, null, 300, ['unit' => 'kg', 'reorder_level' => 4.25]);

        $this->assertSame(6, $this->suggestions()[$loose->id]->suggested, '2 x 4.25 - 2.5 = 6 kg');

        $loose->forceFill(['reorder_level' => 4.2])->save();
        $this->assertSame(5.9, $this->suggestions()[$loose->id]->suggested);
    }

    public function test_what_is_still_coming_on_an_open_purchase_order_counts_and_a_cancelled_one_does_not(): void
    {
        $this->openShop('trader', ['purchase_orders_enabled' => true]);
        $metro = $this->supplier('Metro');
        $sugar = $this->bought('Sugar 50kg', 15, $metro, 100, ['reorder_level' => 20]);
        $fields = ['vendor_id' => $metro->id, 'branch_id' => null, 'order_date' => '2026-11-10', 'expected_date' => null, 'note' => null];

        $small = SavePurchaseOrder::handle(null, $fields, [['product_id' => $sugar->id, 'quantity' => 3, 'expected_cost' => 100]], $this->owner->id);
        $row = $this->suggestions()[$sugar->id];
        $this->assertSame(3, $row->onOrder);
        $this->assertSame(22, $row->suggested, '2 x 20 - (15 + 3)');

        $big = SavePurchaseOrder::handle(null, $fields, [['product_id' => $sugar->id, 'quantity' => 10, 'expected_cost' => 100]], $this->owner->id);
        $this->assertArrayNotHasKey($sugar->id, $this->suggestions(), '15 + 13 on order is above 20');

        CancelPurchaseOrder::handle($big, $this->owner->id, 'Wrong vendor');
        $this->assertSame(22, $this->suggestions()[$sugar->id]->suggested);
        $this->assertSame(1, PurchaseOrder::count(), 'Only the open one is left');
        $this->assertTrue($small->fresh()->isEditable());
    }

    public function test_booked_sales_orders_are_demand_until_delivered_or_cancelled(): void
    {
        $this->openShop('distributor');
        $metro = $this->supplier('Metro');
        $tea = $this->bought('Tea 950g', 50, $metro, 1000, ['reorder_level' => 10]);
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'business_name' => 'Bilal Store', 'phone' => '03001234567']);

        $this->assertArrayNotHasKey($tea->id, $this->suggestions());

        $order = SalesOrders::save(null, $customer->id, [['product_id' => $tea->id, 'quantity' => 45, 'unit_price' => 1400]], null, null, null, $this->owner->id);
        $row = $this->suggestions()[$tea->id];
        $this->assertSame([['reference' => $order->number(), 'kind' => 'Booked order', 'quantity' => 45, 'url' => route('sales-orders.show', $order->id)]], $row->needs);
        $this->assertSame(15, $row->suggested, '2 x 10 - (50 - 45)');
        $this->assertFalse($row->isShort());

        SalesOrders::cancel($order, 'Shop closed');
        $this->assertArrayNotHasKey($tea->id, $this->suggestions());
    }

    public function test_a_confirmed_catering_events_menu_is_demand_for_its_headcount(): void
    {
        // Chicken 10 kg, buns 100, cheese 2 kg, drinks 24, all from Metro; a Zinger is 0.15 kg chicken and a bun.
        $this->openRestaurant('catering');
        $khan = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Imran Khan', 'phone' => '03001234567']);
        $event = CateringEvents::save($this->shop, ['customer_id' => $khan->id, 'title' => 'Walima', 'event_date' => '2026-11-20', 'venue' => 'Model Town', 'guests_expected' => 80], $this->owner->id);
        CateringEvents::saveOption($event, 'Menu A', 1200, [['kind' => 'dish', 'menu_item_id' => $this->zinger->id, 'portions_per_head' => 1]]);

        // Quoted only: nothing is needed yet. Cheese (2 kg) is low on its own.
        $this->assertSame([$this->cheese->id], array_keys($this->suggestions()));

        CateringEvents::confirm($event->fresh(), $event->options()->first()->id, 80, 0, null, null, $this->owner->id);
        $rows = $this->suggestions();

        // Buns: 100 cover the 80 and leave 20, above the threshold.
        $this->assertSame([$this->chicken->id, $this->cheese->id], array_keys($rows), 'The short ones first');
        $this->assertSame(12, $rows[$this->chicken->id]->needs[0]['quantity'], '80 x 0.15 kg');
        $this->assertSame('EV-0001', $rows[$this->chicken->id]->needs[0]['reference']);
        $this->assertTrue($rows[$this->chicken->id]->isShort());
        $this->assertSame(12, $rows[$this->chicken->id]->suggested, '2 x 5 - (10 - 12)');
        $this->assertSame('Metro', $rows[$this->chicken->id]->vendor->name, 'Last bought from');
        $this->assertFalse($rows[$this->cheese->id]->isShort());
    }

    public function test_open_work_orders_need_materials_for_the_units_not_issued_yet_and_what_is_made_is_never_bought(): void
    {
        // Steel 100 kg, paint 20 L, cartons 50; one almirah takes 20 kg steel, 0.5 L paint and a carton.
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [
            ['product_id' => $this->steel->id, 'quantity' => 20],
            ['product_id' => $this->paint->id, 'quantity' => 0.5],
            ['product_id' => $this->carton->id, 'quantity' => 1],
        ]);

        $this->assertSame([], $this->suggestions(), 'The almirah has no stock, but it is made here, not bought');

        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 6, '2026-12-20', null, null, $this->owner->id);
        $rows = $this->suggestions();
        $this->assertSame([$this->steel->id], array_keys($rows));
        $this->assertSame([['reference' => 'MO-0001', 'kind' => 'Work order', 'quantity' => 120, 'url' => route('work-orders.show', $order->id)]], $rows[$this->steel->id]->needs);
        $this->assertSame(30, $rows[$this->steel->id]->suggested, '2 x 5 - (100 - 120)');

        // Materials for 2 units leave stock; the other 4 still need theirs. The same shortfall either way.
        WorkOrders::issue($order, 2, '2026-12-10', $this->owner->id);
        $row = $this->suggestions()[$this->steel->id];
        $this->assertSame(60, $row->stock);
        $this->assertSame(80, $row->needs[0]['quantity']);
        $this->assertSame(30, $row->suggested);
    }

    public function test_the_usual_vendor_wins_over_the_last_one_bought_from(): void
    {
        $this->openShop('bakery');
        $metro = $this->supplier('Metro');
        $makro = $this->supplier('Makro');
        $flour = $this->bought('Flour 10kg', 2, $metro);

        $this->assertSame($metro->id, $this->suggestions()[$flour->id]->vendor->id);
        $this->assertFalse($this->suggestions()[$flour->id]->vendorIsUsual);

        PurchaseSuggestions::setReorder($flour, '8', $makro->id);
        $row = $this->suggestions()[$flour->id];
        $this->assertSame($makro->id, $row->vendor->id);
        $this->assertTrue($row->vendorIsUsual);
        $this->assertSame(14, $row->suggested);

        // Deleting the vendor leaves the product with none set, back to the last Stock In's.
        $makro->delete();
        $this->assertSame($metro->id, $this->suggestions()[$flour->id]->vendor->id);
    }

    public function test_setting_the_level_refuses_bad_values(): void
    {
        $this->openShop('wholesaler');
        $ghee = $this->bought('Ghee 1kg', 5);
        $elsewhere = Vendor::create(['shop_id' => Shop::create(['name' => 'Other', 'business_category' => 'wholesaler'])->id, 'name' => 'Not ours']);

        foreach ([['2.5', null, 'reorderLevel'], ['-1', null, 'reorderLevel'], ['abc', null, 'reorderLevel'], ['3', $elsewhere->id, 'usualVendorId']] as [$level, $vendor, $key]) {
            try {
                PurchaseSuggestions::setReorder($ghee, $level, $vendor);
                $this->fail("Accepted $level / $vendor");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        PurchaseSuggestions::setReorder($ghee, '', '');
        $this->assertNull($ghee->fresh()->reorder_level);
        $this->assertNull($ghee->fresh()->usual_vendor_id);
    }

    public function test_the_product_form_sets_the_level_and_vendor_only_where_the_list_exists(): void
    {
        $this->openShop('wholesaler');
        $metro = $this->supplier('Metro');
        $ghee = $this->bought('Ghee 1kg', 5);
        $this->formCategory();

        Volt::test('products.index')->call('openEdit', $ghee->id)
            ->assertSee('data-reorder-fields', false)
            ->set('reorder_level', '30')->set('usual_vendor_id', (string) $metro->id)
            ->call('save')->assertHasNoErrors();
        $this->assertSame(30, $ghee->fresh()->reorder_level);
        $this->assertSame($metro->id, $ghee->fresh()->usual_vendor_id);

        Volt::test('products.index')->call('openEdit', $ghee->id)->assertSet('reorder_level', '30')
            ->set('reorder_level', '1.5')->call('save')->assertHasErrors('reorder_level');

        // A kiryana's form has no such fields, and saving leaves the columns alone.
        $this->openShop('kiryana');
        $soap = $this->bought('Soap', 3);
        $this->formCategory();
        Volt::test('products.index')->call('openEdit', $soap->id)->assertDontSee('data-reorder-fields', false)
            ->set('reorder_level', '9')->call('save')->assertHasNoErrors();
        $this->assertNull($soap->fresh()->reorder_level);
    }

    public function test_ordering_a_vendors_group_opens_the_usual_form_filled_in_and_saving_takes_it_off_the_list(): void
    {
        $this->openShop('wholesaler', ['purchase_orders_enabled' => true]);
        $metro = $this->supplier('Metro');
        $ghee = $this->bought('Ghee 1kg', 2, $metro, 400);
        $oil = $this->bought('Oil 5L', 4, $metro, 2500);
        $rice = $this->bought('Rice 25kg', 1, null, 5000);
        $fine = $this->bought('Tea', 50, $metro);

        $screen = Volt::test('purchase-suggestions.index')
            ->assertSee('data-order-group="'.$metro->id.'"', false)
            ->assertSee('data-order-group="0"', false);
        $this->assertSame(['suggested' => $ghee->id.','.$oil->id, 'vendor' => $metro->id], $this->linkQuery($screen->html(), 'data-order-group="'.$metro->id.'"'));

        // Only products still suggested come in, at today's quantities: never Tea, never what the link says.
        $form = Livewire::withQueryParams(['suggested' => $ghee->id.','.$oil->id.','.$fine->id, 'vendor' => (string) $metro->id])->test('purchase-orders.form')
            ->assertSet('vendorId', (string) $metro->id)
            ->assertSet('fromSuggestions', true)
            ->assertSee('data-from-suggestions', false);
        $this->assertSame([
            ['product_id' => (string) $ghee->id, 'quantity' => '8', 'expected_cost' => '400'],
            ['product_id' => (string) $oil->id, 'quantity' => '6', 'expected_cost' => '2500'],
        ], array_values($form->get('lines')));

        $form->set('expectedDate', '2026-11-15')->call('save')->assertHasNoErrors();
        $order = PurchaseOrder::sole();
        $this->assertSame($metro->id, $order->vendor_id);
        $this->assertSame([8, 6], $order->lines->pluck('quantity')->all());
        $this->assertSame([$rice->id], array_keys($this->suggestions()), 'Ordered: on order now');
    }

    public function test_a_plain_new_order_and_a_shop_without_the_list_are_untouched(): void
    {
        $this->openShop('kiryana', ['purchase_orders_enabled' => true]);
        $soap = $this->bought('Soap', 1, $this->supplier('Metro'));

        Livewire::withQueryParams(['suggested' => (string) $soap->id])->test('purchase-orders.form')
            ->assertSet('fromSuggestions', false)->assertSet('vendorId', '')
            ->assertSet('lines', [1 => ['product_id' => '', 'quantity' => '', 'expected_cost' => '']]);

        $this->openShop('wholesaler', ['purchase_orders_enabled' => true]);
        Volt::test('purchase-orders.form')->assertSet('fromSuggestions', false)
            ->assertSet('lines', [1 => ['product_id' => '', 'quantity' => '', 'expected_cost' => '']]);
    }

    public function test_without_purchase_orders_on_the_plan_the_list_points_to_stock_in(): void
    {
        $this->openShop('wholesaler');
        $this->bought('Ghee 1kg', 2, $this->supplier('Metro'));

        Volt::test('purchase-suggestions.index')
            ->assertSee('data-no-purchase-orders', false)
            ->assertDontSee('data-order-group', false)
            ->assertDontSee('data-order=', false)
            ->assertSee(route('stock-ins.index'), false);
    }

    public function test_the_screen_sets_a_level_filters_by_vendor_and_staff_without_products_cannot_set_one(): void
    {
        $this->openShop('wholesaler');
        $metro = $this->supplier('Metro');
        $ghee = $this->bought('Ghee 1kg', 2, $metro);
        $rice = $this->bought('Rice 25kg', 1);

        Volt::test('purchase-suggestions.index')
            ->assertSee('Ghee 1kg')->assertSee('Rice 25kg')
            ->set('vendor', 'none')->assertDontSee('Ghee 1kg')->assertSee('Rice 25kg')
            ->set('vendor', (string) $metro->id)->assertSee('Ghee 1kg')->assertDontSee('Rice 25kg')
            ->set('vendor', '')->set('search', 'ric')->assertDontSee('Ghee 1kg')->assertSee('Rice 25kg')
            ->set('search', '')
            ->call('openReorder', $ghee->id)->set('reorderLevel', '1')->call('saveReorder')->assertHasNoErrors()
            ->assertDontSee('Ghee 1kg', 'Stock 2 is above its new level of 1')
            ->call('openReorder', $rice->id)->set('reorderLevel', '0.5')->call('saveReorder')->assertHasErrors('reorderLevel');

        $clerk = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => \App\Models\Role::create(['shop_id' => $this->shop->id, 'name' => 'Store', 'permissions' => ['stock-ins']])->id]);
        $this->actingAs($clerk);
        Volt::test('purchase-suggestions.index')->assertDontSee('data-set-reorder', false)->call('openReorder', $rice->id)->assertForbidden();
    }

    public function test_another_shops_products_orders_and_vendors_never_show(): void
    {
        $this->openShop('wholesaler');
        $mine = $this->bought('Ghee 1kg', 2, $this->supplier('Metro'));
        $myShop = $this->shop;
        $me = $this->owner;

        $this->openShop('distributor');
        $theirs = $this->bought('Their ghee', 2, $this->supplier('Their vendor'));

        $this->actingAs($me);
        $this->assertSame([$mine->id], PurchaseSuggestions::for($myShop)->map(fn ($row) => $row->product->id)->all());
        Volt::test('purchase-suggestions.index')->assertSee('Ghee 1kg')->assertDontSee('Their ghee')->assertDontSee('Their vendor');
        $this->assertSame([], PurchaseSuggestions::for($myShop, [$theirs->id])->all());
    }

    /** The sub-category bought() files products under, so the product form's own rules pass. */
    private function formCategory(): void
    {
        $accessory = \App\Models\MainCategory::firstOrCreate(['shop_id' => $this->shop->id, 'slug' => 'accessory'], ['name' => 'Accessory', 'is_builtin' => true]);
        \App\Models\AccessoryCategoryOption::firstOrCreate(['shop_id' => $this->shop->id, 'main_category_id' => $accessory->id, 'name' => 'Stock']);
    }

    /** The query string of the link carrying $marker. */
    private function linkQuery(string $html, string $marker): array
    {
        $this->assertSame(1, preg_match('/<a\b[^>]*href="([^"]+)"[^>]*'.preg_quote($marker, '/').'/', $html, $match), 'No link with '.$marker);
        parse_str((string) parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $query);

        return array_map(fn ($value) => ctype_digit((string) $value) ? (int) $value : $value, $query);
    }
}
