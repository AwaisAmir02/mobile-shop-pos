<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Enums\TypeModule;
use App\Mail\VerificationCodeMail;
use App\Models\MainCategory;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;
use App\Models\User;
use App\Services\BusinessCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class BusinessCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected const MOBILE_ROUTES = ['balance-loads.index', 'wallet-loads.index', 'sim-sales.index', 'bills.index', 'nadra-verifications.index', 'repairs.index'];

    protected function signUp(string $category): User
    {
        Mail::fake();
        $component = Livewire::test('signup.form', ['plan' => (string) $this->groupPlan()->id]);
        $this->travel(5)->seconds();

        $component->set('shopName', 'Madina Store')->set('businessCategory', $category)->set('ownerName', 'Usman')
            ->set('phone', '0300 1234567')->set('email', 'usman@example.pk')
            ->set('password', 'secret-pass-1')->set('password_confirmation', 'secret-pass-1')
            ->call('submit')->assertHasNoErrors()
            ->set('code', Mail::sent(VerificationCodeMail::class)->last()->code)->call('verify')->assertHasNoErrors();

        return User::where('email', 'usman@example.pk')->sole();
    }

    protected function categoryNames(Shop $shop): array
    {
        return MainCategory::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id)->orderBy('id')->pluck('name')->all();
    }

    public function test_a_kiryana_signup_gets_no_mobile_screens_or_categories(): void
    {
        $owner = $this->signUp('kiryana');
        $shop = $owner->shop;

        $this->assertSame(BusinessCategory::Kiryana, $shop->business_category);
        $this->assertNull($shop->hidden_screens);
        $this->assertSame([TypeModule::BalanceLoads, TypeModule::WalletLoads, TypeModule::Bills], $shop->switchableModules());
        $this->assertSame(['Grocery', 'Household'], $this->categoryNames($shop));
        $this->assertTrue($shop->isScreenHidden('settings-percentage'));

        $this->actingAs($owner->fresh());
        foreach (self::MOBILE_ROUTES as $route) {
            $this->get(route($route))->assertForbidden();
        }

        $this->get(route('dashboard'))->assertOk()->assertDontSee('Balance Loaded')->assertDontSee('NADRA Verifications')->assertSee('Sales Revenue')->assertSee('Expenses');
        $this->get(route('settings.index'))->assertSee("setTab('modules')", false)->assertDontSee("setTab('percentage')", false)->assertDontSee("setTab('networks')", false);
    }

    public function test_a_mobile_shop_signup_keeps_everything_visible(): void
    {
        $owner = $this->signUp('mobile_electronics');

        $this->assertNull($owner->shop->hidden_screens);
        $this->assertSame([], array_diff($this->categoryNames($owner->shop), ['Mobile Phone', 'Accessory']));

        $this->actingAs($owner->fresh())->get(route('repairs.index'))->assertOk();
        $this->get(route('dashboard'))->assertSee('Balance Loaded')->assertSee('Repairs Revenue');
    }

    public function test_the_category_is_required_at_signup(): void
    {
        Mail::fake();
        $component = Livewire::test('signup.form');
        $this->travel(5)->seconds();

        $component->set('shopName', 'Madina Store')->set('ownerName', 'Usman')->set('phone', '0300 1234567')
            ->set('email', 'usman@example.pk')->set('password', 'secret-pass-1')->set('password_confirmation', 'secret-pass-1')
            ->call('submit')->assertHasErrors(['businessCategory']);

        $component->set('businessCategory', 'spaceship')->call('submit')->assertHasErrors(['businessCategory']);
        Mail::assertNothingSent();
    }

    public function test_a_kiryana_owner_can_turn_bills_on_and_off_again_but_never_repairs(): void
    {
        $owner = $this->signUp('kiryana');
        $this->actingAs($owner->fresh());

        Livewire::test('settings.modules')->assertSee('Kiryana')->assertDontSee('SIM sales')->assertDontSee('NADRA')->assertDontSee('Repairs')->call('toggle', 'bills');
        $this->get(route('bills.index'))->assertOk();
        $this->get(route('dashboard'))->assertSee('Bills Collected')->assertDontSee('Balance Loaded');
        $this->assertFalse($owner->shop->fresh()->isScreenHidden('settings-percentage'));

        foreach (['sim-sales', 'nadra', 'repairs', 'stock', 'sales', 'nonsense'] as $module) {
            Livewire::test('settings.modules')->call('toggle', $module)->assertNotFound();
        }

        Livewire::test('settings.modules')->call('toggle', 'bills');
        $this->actingAs($owner->fresh())->get(route('bills.index'))->assertForbidden();
    }

    public function test_a_mobile_shop_hides_and_shows_its_own_counter_modules(): void
    {
        $owner = $this->signUp('mobile_electronics');
        $this->actingAs($owner->fresh());

        Livewire::test('settings.modules')->call('toggle', 'repairs');
        $this->actingAs($owner->fresh())->get(route('repairs.index'))->assertForbidden();
        Livewire::test('settings.modules')->call('toggle', 'repairs');
        $this->actingAs($owner->fresh())->get(route('repairs.index'))->assertOk();
    }

    public function test_an_admin_hard_disable_cannot_be_undone_by_the_owner(): void
    {
        $owner = $this->signUp('kiryana');
        $shop = $owner->shop;
        $shop->update(['disabled_screens' => ['bills', 'bills-edit-cancel']]);
        $this->actingAs($owner->fresh());

        Livewire::test('settings.modules')->assertSee('Turned off for your shop by HisabOKitab');
        Livewire::test('settings.modules')->call('toggle', 'bills');

        $this->assertFalse($shop->fresh()->isScreenHidden('bills'));
        $this->get(route('bills.index'))->assertForbidden();
    }

    public function test_only_the_owner_manages_modules(): void
    {
        $owner = $this->signUp('kiryana');
        $role = Role::create(['shop_id' => $owner->shop_id, 'name' => 'Manager', 'permissions' => ['settings', 'repairs', 'dashboard']]);
        $staff = User::factory()->staff()->create(['shop_id' => $owner->shop_id, 'role_id' => $role->id]);

        Livewire::actingAs($staff)->test('settings.modules')->assertForbidden();
        $this->actingAs($staff)->get(route('repairs.index'))->assertForbidden();
    }

    public function test_shops_without_a_category_are_untouched(): void
    {
        $shop = Shop::create(['name' => 'Old Shop']);
        $owner = User::factory()->create(['shop_id' => $shop->id]);
        $role = Role::create(['shop_id' => $shop->id, 'name' => 'Cashier', 'permissions' => ['dashboard', 'sales']]);
        $staff = User::factory()->staff()->create(['shop_id' => $shop->id, 'role_id' => $role->id]);

        app(BusinessCategories::class)->applyDefaults($shop);
        $this->assertNull($shop->fresh()->hidden_screens);

        foreach (self::MOBILE_ROUTES as $route) {
            $this->actingAs($owner)->get(route($route))->assertOk();
        }

        $this->actingAs($staff)->get(route('dashboard'))->assertSee('Balance Loaded')->assertSee('NADRA Verifications');
    }

    public function test_changing_a_shops_category_moves_its_screens_and_categories_at_once(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'shop_id' => null]);
        $this->actingAs($admin);

        $plan = Plan::create(['business_group' => \App\Enums\BusinessGroup::Retail, 'name' => 'Shop', 'price' => 1000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => [], 'feature_flags' => [], 'trial_days' => 15, 'is_active' => true]);

        Livewire::test('admin.shops.create')
            ->set('businessGroup', 'retail')->set('businessCategory', 'clothing')->set('planId', (string) $plan->id)
            ->set('shopName', 'Style Hub')->set('ownerName', 'Owner')->set('phone', '03001234567')->set('email', 'owner@stylehub.pk')
            ->set('password', 'Password123!')->set('password_confirmation', 'Password123!')
            ->call('save')->assertHasNoErrors();

        $shop = Shop::where('name', 'Style Hub')->sole();
        $this->assertSame(BusinessCategory::Clothing, $shop->business_category);
        $this->assertContains('Kids', $this->categoryNames($shop));
        $this->assertSame(['Men', 'Women', 'Kids'], $this->categoryNames($shop));
        $this->assertTrue($shop->isScreenHidden('repairs'));

        Livewire::test('admin.shops.show', ['shop' => $shop])->set('businessCategory', 'mobile_electronics')->call('saveInfo')->assertHasNoErrors();
        $shop->refresh();
        $this->assertSame(BusinessCategory::MobileElectronics, $shop->business_category);
        $this->assertFalse($shop->isScreenHidden('repairs'));

        // Back again: the mobile categories it never used go with the type.
        MainCategory::ensureDefaultsExist($shop->id);
        $this->assertContains('Mobile Phone', $this->categoryNames($shop));
        Livewire::test('admin.shops.show', ['shop' => $shop])->set('businessCategory', 'clothing')->call('saveInfo')->assertHasNoErrors();
        $this->assertSame(['Men', 'Women', 'Kids'], $this->categoryNames($shop));

        Livewire::test('admin.shops.show', ['shop' => $shop->fresh()])->call('applyCategoryDefaults')->call('applyCategoryDefaults');
        $this->assertSame(1, collect($this->categoryNames($shop))->filter(fn ($name) => $name === 'Kids')->count());
    }

    public function test_the_google_completion_page_asks_for_the_category(): void
    {
        $this->groupPlan();
        session([\App\Http\Controllers\Auth\SocialLoginController::PENDING_KEY => ['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'sana@example.pk', 'name' => 'Sana']]);

        Livewire::test('signup.complete')->set('shopName', 'Sweet Bites')->set('phone', '0321 5556667')->call('submit')->assertHasErrors(['businessCategory']);

        Livewire::test('signup.complete')->set('shopName', 'Sweet Bites')->set('businessCategory', 'pharmacy')->set('phone', '0321 5556667')->call('submit')->assertHasNoErrors();

        $shop = Shop::where('name', 'Sweet Bites')->sole();
        $this->assertSame(BusinessCategory::Pharmacy, $shop->business_category);
        $this->assertContains('Medicines', $this->categoryNames($shop));
        $this->assertTrue($shop->isScreenHidden('repairs'));
    }
}
