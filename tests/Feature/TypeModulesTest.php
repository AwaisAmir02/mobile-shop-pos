<?php

namespace Tests\Feature;

use App\Enums\TypeModule;
use App\Models\Product;
use App\Models\Repair;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * What a shop can reach follows its kind of business each time a page opens
 * (Shop::showsModule over TypeProfile): the owner's own switches, records that
 * keep a screen open, a change of type, and the same answer from the menu and
 * the route.
 */
class TypeModulesTest extends TestCase
{
    use RefreshDatabase;

    private function open(string $type, array $attributes = []): User
    {
        $shop = Shop::create(['name' => 'Shop', 'business_category' => $type] + $attributes);
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $this->actingAs($owner);

        return $owner;
    }

    private function fresh(User $user): void
    {
        $this->actingAs(User::find($user->id));
    }

    /** A menu or button link to exactly this screen. */
    private function link(string $route): string
    {
        return 'href="'.route($route).'"';
    }

    public function test_a_salon_has_no_products_until_its_owner_switches_them_on(): void
    {
        $owner = $this->open('salon');

        foreach (['products.index', 'stock-ins.index', 'stock-ins.history', 'vendors.index', 'reports.stock', 'reports.stock-movements'] as $route) {
            $this->get(route($route))->assertForbidden();
        }

        // Its service menu shares the Products permission and stays open.
        $this->get(route('service-menu.index'))->assertOk();
        $this->get(route('sales.index'))->assertOk();

        Livewire::test('settings.modules')->assertSee('Products & stock')->call('toggle', 'stock');
        $this->fresh($owner);
        $this->assertSame(['stock'], $owner->shop->fresh()->enabled_modules);
        $this->get(route('products.index'))->assertOk()->assertSee('Retail products')->assertDontSee('Mobile Phone')->assertDontSee('Accessory');
        $this->get(route('stock-ins.index'))->assertOk();
        $this->get(route('dashboard'))->assertSee($this->link('products.index'), false)->assertSee($this->link('stock-ins.history'), false);

        Livewire::test('settings.modules')->call('toggle', 'stock');
        $this->fresh($owner);
        $this->get(route('products.index'))->assertForbidden();
    }

    public function test_a_restaurant_sells_on_food_orders_and_can_add_the_register(): void
    {
        $owner = $this->open('restaurant');

        $this->get(route('sales.index'))->assertForbidden();
        $this->get(route('promotions.index'))->assertForbidden();
        // Its food bills are sales: their history stays, without buttons to a register it doesn't have.
        $this->get(route('sales.history'))->assertOk()->assertDontSee($this->link('sales.index'), false);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-new-sale', false)->assertSee('New Order')->assertDontSee('New Sale')->assertDontSee($this->link('sales.index'), false);

        Livewire::test('settings.modules')->call('toggle', 'sales');
        $this->fresh($owner);
        $this->get(route('sales.index'))->assertOk();
        $this->get(route('promotions.index'))->assertOk();
        // The button still opens where a kitchen bills.
        $this->get(route('dashboard'))->assertSee('New Order')->assertSee($this->link('sales.index'), false);
    }

    public function test_a_bakery_keeps_its_counter_and_a_shop_its_new_sale_button(): void
    {
        $this->open('bakery');
        $this->get(route('sales.index'))->assertOk();
        $this->get(route('dashboard'))->assertSee('New Order');

        $this->open('clothing');
        $this->get(route('dashboard'))->assertSee('New Sale')->assertDontSee('New Order');
    }

    public function test_food_staff_without_food_orders_access_get_the_register_button_instead(): void
    {
        $owner = $this->open('bakery');
        $role = Role::create(['shop_id' => $owner->shop_id, 'name' => 'Counter', 'permissions' => ['dashboard', 'sales']]);
        $this->actingAs(User::factory()->staff()->create(['shop_id' => $owner->shop_id, 'role_id' => $role->id]));

        $this->get(route('dashboard'))->assertOk()->assertDontSee('New Order')->assertSee('New Sale');
    }

    public function test_a_module_with_records_stays_open_and_can_still_be_hidden(): void
    {
        $owner = $this->open('kiryana');
        $this->get(route('repairs.history'))->assertForbidden();

        Repair::create(['shop_id' => $owner->shop_id, 'user_id' => $owner->id, 'category' => 'mobile', 'description' => 'Screen', 'amount' => 500, 'service_charges' => 500, 'total' => 500, 'amount_paid' => 500, 'payment_status' => 'paid']);
        $this->fresh($owner);

        $this->get(route('repairs.history'))->assertOk();
        $this->get(route('dashboard'))->assertSee($this->link('repairs.history'), false);
        Livewire::test('settings.modules')->assertSee('has records from before')->call('toggle', 'repairs');
        $this->fresh($owner);
        $this->get(route('repairs.history'))->assertForbidden();
        $this->assertSame(1, Repair::withoutGlobalScopes()->count());

        Livewire::test('settings.modules')->call('toggle', 'repairs');
        $this->fresh($owner);
        $this->get(route('repairs.history'))->assertOk();
    }

    public function test_a_schools_existing_products_keep_their_screens(): void
    {
        $owner = $this->open('school');
        $this->get(route('products.index'))->assertForbidden();

        Product::create(['shop_id' => $owner->shop_id, 'type' => 'books', 'name' => 'Maths 5', 'price' => 400, 'stock_quantity' => 3, 'details' => []]);
        $this->fresh($owner);
        $this->get(route('products.index'))->assertOk()->assertSee('Maths 5');
    }

    public function test_a_food_bill_alone_does_not_bring_the_register_back(): void
    {
        $owner = $this->open('restaurant');
        $sale = Sale::create(['shop_id' => $owner->shop_id, 'user_id' => $owner->id, 'subtotal' => 900, 'total' => 900, 'amount_paid' => 900]);
        DB::table('sales')->where('id', $sale->id)->update(['source' => 'food']);
        $this->assertFalse($owner->shop->showsModule(TypeModule::Sales));

        DB::table('sales')->where('id', $sale->id)->update(['source' => 'in_store']);
        $this->assertTrue($owner->shop->fresh()->showsModule(TypeModule::Sales));
    }

    public function test_changing_type_changes_the_screens_at_once_and_drops_a_stale_switch(): void
    {
        $owner = $this->open('gym');
        Product::create(['shop_id' => $owner->shop_id, 'type' => 'supplements', 'name' => 'Whey', 'price' => 9000, 'stock_quantity' => 1, 'details' => []]);
        $owner->shop->setModule(TypeModule::Stock, false);
        $this->fresh($owner);
        $this->get(route('products.index'))->assertForbidden();

        // A kiryana store always has products: the gym owner's old "hide" doesn't follow it.
        Shop::whereKey($owner->shop_id)->update(['business_category' => 'kiryana']);
        $this->fresh($owner);
        $this->get(route('products.index'))->assertOk();
        $this->get(route('dashboard'))->assertOk()->assertSee('Udhaar')->assertDontSee('Fees Due');

        Shop::whereKey($owner->shop_id)->update(['business_category' => 'mobile_electronics']);
        $this->fresh($owner);
        $this->get(route('repairs.index'))->assertOk();
        $this->get(route('products.index'))->assertOk()->assertSee('Mobile Phone');
    }

    public function test_a_related_trades_modules_count_too(): void
    {
        $owner = $this->open('restaurant', ['business_addons' => ['bakery']]);

        $this->get(route('sales.index'))->assertOk();
        $this->assertNotContains(TypeModule::Sales, $owner->shop->switchableModules());
    }

    public function test_the_words_follow_the_type_on_the_screens_themselves(): void
    {
        $this->open('school');
        $this->get(route('customers.index'))->assertOk()->assertSee('Add Family')->assertSee('<title>Families', false)->assertDontSee('Add Customer');
        $this->get(route('udhaar.index'))->assertOk()->assertSee('<title>Fee Dues', false)->assertSee('What each family owes')->assertSee('Loan Given')->assertSee('Partial or On credit on the register')->assertDontSee('Udhaar');

        $this->open('wholesaler');
        $this->get(route('vendors.index'))->assertOk()->assertSee('Add Supplier')->assertSee('<title>Suppliers', false)->assertDontSee('Add Vendor');
        $this->get(route('reports.index'))->assertSee('Receivables')->assertDontSee('Udhaar');
        $this->get(route('settings.index', ['tab' => 'roles']))->assertSee('Receivables')->assertSee('Suppliers')->assertDontSee('Udhaar');

        $this->open('mobile_electronics');
        $this->get(route('udhaar.index'))->assertOk()->assertSee('Udhaar Given')->assertSee('<title>Udhaar', false);
        $this->get(route('customers.index'))->assertSee('Add Customer');
    }

    public function test_the_migration_turns_the_old_hidden_list_into_choices(): void
    {
        $seeded = ['balance-loads', 'balance-loads-edit-cancel', 'wallet-loads', 'wallet-loads-edit-cancel', 'sim-sales', 'sim-sales-edit-cancel', 'settings-networks', 'bills', 'bills-edit-cancel', 'settings-bill-config', 'nadra-verifications', 'nadra-verifications-edit-cancel', 'repairs', 'repairs-edit-cancel', 'settings-percentage'];
        $kiryana = Shop::create(['name' => 'A', 'business_category' => 'kiryana', 'hidden_screens' => $seeded]);
        $withBills = Shop::create(['name' => 'B', 'business_category' => 'kiryana', 'hidden_screens' => array_values(array_diff($seeded, ['bills', 'bills-edit-cancel', 'settings-bill-config']))]);
        $mobile = Shop::create(['name' => 'C', 'business_category' => 'mobile_electronics', 'hidden_screens' => ['repairs', 'repairs-edit-cancel']]);

        // The column is already there, so only its data step runs.
        (require database_path('migrations/2027_01_03_090000_add_enabled_modules_to_shops.php'))->up();

        $this->assertNull($kiryana->fresh()->hidden_screens);
        $this->assertFalse($kiryana->fresh()->showsModule(TypeModule::Bills));
        $this->assertTrue($withBills->fresh()->showsModule(TypeModule::Bills));
        $this->assertFalse($withBills->fresh()->showsModule(TypeModule::WalletLoads));
        // A mobile shop's own choice is kept.
        $this->assertFalse($mobile->fresh()->showsModule(TypeModule::Repairs));
    }
}
