<?php

namespace Tests\Feature;

use App\Actions\FoodOrders;
use App\Actions\FoodSetup;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\MenuItem;
use App\Models\Role;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * The Food screens: each opens, the order screen takes an order from the
 * menu to the bill, the kitchen display, the print views, who may void, and
 * the compliance wording (no tax-authority compliance or certification claim).
 */
class FoodScreensTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('restaurant', ['business_addons' => ['bakery']]);
    }

    public function test_every_food_screen_opens_for_the_owner(): void
    {
        foreach (['/food-orders', '/kitchen', '/menu', '/food-setup', '/riders', '/production', '/cake-orders', '/food-reports'] as $path) {
            $this->get($path)->assertOk();
        }

        $this->get('/food-orders')->assertSee('T1')->assertSee('New Dine-in')->assertSee('New Takeaway')->assertSee('New Delivery');
    }

    public function test_an_order_goes_from_the_menu_to_the_kitchen_to_the_bill_on_the_screen(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id, 'waiter_id' => $this->bilal->id], $this->owner->id);

        $screen = Livewire::test('food-orders.show', ['order' => $order])
            ->call('pick', $this->fries->id)
            ->call('pick', $this->zinger->id)
            ->assertDispatched('open-modal', name: 'pick-options')
            ->set('picked.'.$this->size->id, (string) $this->optionIds('Large')[0])
            ->call('addPicked')
            ->call('send')
            ->assertSee('Ticket 1');

        $this->assertSame([FoodItemStatus::Sent, FoodItemStatus::Sent], FoodOrderItem::orderBy('id')->pluck('status')->all());

        $screen->call('openBill')->assertSee('Rs 1,050.00')->call('bill')->assertHasNoErrors();

        $this->assertSame(FoodOrderStatus::Billed, $order->fresh()->status);
        $this->assertSame(1050.0, (float) Sale::sole()->total);
    }

    public function test_splitting_on_the_screen_moves_one_item_at_a_time(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $fries = FoodOrders::addMenuItem($order, $this->fries->id, 3);

        Livewire::test('food-orders.show', ['order' => $order])
            ->call('openBill')
            ->call('addShare')
            ->call('moveOne', $fries->id, 0, 1)
            ->assertSet('shares.0.quantities.'.$fries->id, '2')
            ->assertSet('shares.1.quantities.'.$fries->id, '1')
            ->call('bill')
            ->assertHasNoErrors();

        $this->assertSame([500.0, 250.0], Sale::orderBy('id')->pluck('total')->map(fn ($t) => (float) $t)->all());
    }

    public function test_the_kitchen_display_shows_sent_tickets_and_marks_them_ready(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        FoodOrders::addMenuItem($order, $this->fries->id, 2, [], 'Extra crispy');
        FoodOrders::send($order);

        Livewire::test('kitchen.index')->assertSee('2 × Fries')->assertSee('Extra crispy')
            ->call('ticketReady', $order->id, 1)
            ->assertSee('Nothing to cook');

        $this->assertSame(FoodItemStatus::Ready, FoodOrderItem::sole()->status);
    }

    public function test_the_kitchen_ticket_and_the_receipt_print_from_the_browser(): void
    {
        FoodSetup::saveSettings($this->shop->fresh(), ['food_dine_in' => true, 'food_tips_enabled' => true, 'food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_tax_authority' => 'Our tax office']);
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t2->id], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()], 'No mayo');
        FoodOrders::send($order);

        $this->get(route('food-orders.kot', [$order, 1]))->assertOk()->assertSee('window.print()', false)->assertSee('Grill')->assertSee('1 × Zinger burger')->assertSee('No mayo');

        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [$line->id => 1], 'payment_method' => 'cash']], $this->owner->id);
        $this->get(route('food-orders.receipt', $sale))->assertOk()->assertSee('Sales tax 16% · Our tax office')->assertSee('96.00')->assertSee('Rs 696.00');
    }

    public function test_only_someone_who_may_edit_sales_can_void_a_sent_line(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 1);
        FoodOrders::send($order);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Waiter', 'permissions' => ['food-orders']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]));

        Livewire::test('food-orders.show', ['order' => $order])->assertDontSee('data-void="'.$line->id.'"', false)->call('askVoid', $line->id)->assertForbidden();
    }

    public function test_a_waiter_without_the_kitchen_screen_cant_open_it(): void
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Waiter', 'permissions' => ['food-orders']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]));

        $this->get('/food-orders')->assertOk();
        $this->get('/kitchen')->assertForbidden();
        $this->get('/menu')->assertForbidden();
    }

    public function test_the_menu_screen_saves_an_item_with_its_recipe_and_the_allergen_note_is_the_shops_own(): void
    {
        Livewire::test('menu.index')
            ->call('editItem')
            ->set('name', 'Chicken karahi')
            ->set('price', '1800')
            ->set('allergenNote', 'Contains dairy')
            ->set('recipe.0.product_id', (string) $this->chicken->id)
            ->set('recipe.0.quantity', '0.5')
            ->call('saveItem')
            ->assertHasNoErrors()
            ->assertSee('Your allergen note: Contains dairy');

        $karahi = MenuItem::where('name', 'Chicken karahi')->sole();
        $this->assertSame([$this->chicken->id => 0.5], \App\Actions\Recipes::needsFor($karahi, [], 1));
    }

    public function test_food_setup_saves_the_bill_settings_and_says_it_files_nothing(): void
    {
        Livewire::test('food-setup.index')
            ->assertSee('This doesn\'t connect to or file anything with PRA, SRB, KPRA or FBR', false)
            ->set('taxEnabled', true)
            ->set('taxCashRate', '16')
            ->set('taxCardRate', '8')
            ->set('serviceChargePercent', '5')
            ->set('serviceChargeTypes', ['dine_in'])
            ->call('saveSettings')
            ->assertHasNoErrors();

        $shop = $this->shop->fresh();
        $this->assertSame([true, '16.00', '8.00', '5.00', ['dine_in']], [$shop->food_tax_enabled, $shop->food_tax_cash_rate, $shop->food_tax_card_rate, $shop->food_service_charge_percent, $shop->food_service_charge_types]);
    }

    public function test_riders_send_deliver_and_hand_in_on_the_screen(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'delivery', 'delivery_name' => 'Hina', 'delivery_phone' => '03001234567', 'delivery_address' => 'House 4, Street 9, DHA'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 2);
        [$sale] = FoodOrders::bill($order, [['quantities' => [$line->id => 2], 'payment_method' => null]], $this->owner->id);

        $screen = Livewire::test('riders.index')->assertSee($sale->invoiceNumber())
            ->set('assign.'.$sale->id, (string) $this->asif->id)
            ->call('dispatchRider', $sale->id);
        $shipment = \App\Models\Shipment::sole();
        $screen->call('delivered', $shipment->id)
            ->set('handIn.'.$this->asif->id, [(string) $shipment->id])
            ->call('settle', $this->asif->id);

        $this->assertSame(0.0, $sale->fresh()->amountDue());
    }

    public function test_production_and_cake_orders_work_on_their_screens(): void
    {
        $cake = \App\Models\Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Tea cake', 'price' => 300, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Bakery']]);

        Livewire::test('production.index')
            ->call('editRecipe', $cake->id)
            ->set('recipe.0.product_id', (string) $this->bun->id)
            ->set('recipe.0.quantity', '2')
            ->call('saveRecipe')
            ->set('productId', (string) $cake->id)
            ->set('quantity', '10')
            ->set('expiryDate', '2026-11-15')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('Tea cake');

        $this->assertSame(10.0, (float) $cake->fresh()->stock_quantity);

        Livewire::test('cake-orders.index')
            ->call('openBooking')
            ->set('newName', 'Ayesha')
            ->set('newPhone', '03001112223')
            ->set('size', '2 pound')
            ->set('flavour', 'Chocolate')
            ->set('pickupAt', '2026-11-12T17:00')
            ->set('price', '3000')
            ->set('deposit', '1000')
            ->call('book')
            ->assertHasNoErrors()
            ->assertSee('CK-0001');
    }

    public function test_food_reports_open_with_the_tax_caveat(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway', 'waiter_id' => $this->bilal->id], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()]);
        FoodOrders::bill($order, [['quantities' => [$line->id => 1], 'tip' => 50, 'payment_method' => 'cash']], $this->owner->id);

        $this->get('/food-reports')->assertOk()->assertSee('Zinger burger (Regular)')->assertSee('Not filed anywhere')->assertSee('Bilal');
    }

    public function test_no_food_screen_or_page_claims_tax_compliance_or_a_food_safety_certification(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 1);
        FoodOrders::send($order);
        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [$line->id => 1], 'payment_method' => 'cash']], $this->owner->id);

        $pages = ['/food-orders', '/food-orders/'.$order->id, '/kitchen', '/menu', '/food-setup', '/riders', '/production', '/cake-orders', '/food-reports', route('food-orders.receipt', $sale), route('food-orders.kot', [$order, 1])];
        auth()->logout();
        $site = ['/industries/food-restaurants', '/industries/restaurants', '/industries/home-kitchens', '/industries/bakeries-sweets'];

        foreach ($site as $path) {
            $this->assertNoClaims($this->get($path)->assertOk()->getContent(), $path);
        }

        $this->actingAs($this->owner);
        foreach ($pages as $path) {
            $this->assertNoClaims($this->get($path)->assertOk()->getContent(), $path);
        }
    }

    protected function assertNoClaims(string $html, string $where): void
    {
        $text = strtolower(strip_tags($html));

        foreach (['compliant', 'compliance', 'certified', 'certification', 'approved by', 'pfa approved', 'fbr integrated', 'pra integrated', 'e-invoicing', 'fiscal'] as $claim) {
            $this->assertStringNotContainsString($claim, $text, "$where says \"$claim\"");
        }
    }
}
