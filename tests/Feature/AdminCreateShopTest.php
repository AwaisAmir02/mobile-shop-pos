<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Mail\NewSignupMail;
use App\Mail\ShopCreatedMail;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin Create shop form: a Super Admin setting up a business the way it
 * would sign itself up (kind of business, a plan sold to it, the owner's
 * login by email or mobile), billed like a signup, with the login emailed.
 */
class AdminCreateShopTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->admin = User::factory()->create(['is_super_admin' => true, 'shop_id' => null]);
        $this->actingAs($this->admin);
    }

    protected function plan(BusinessGroup $group, string $name, array $attributes = []): Plan
    {
        return Plan::create($attributes + ['business_group' => $group, 'name' => $name, 'price' => 2000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => [], 'feature_flags' => [], 'trial_days' => 15, 'is_active' => true]);
    }

    protected function filled(Plan $plan, array $overrides = []): Testable
    {
        $form = Livewire::test('admin.shops.create')
            ->set('businessGroup', $plan->business_group->value)
            ->set('businessCategory', $overrides['businessCategory'] ?? 'kiryana')
            ->set('planId', (string) $plan->id);

        foreach ($overrides + ['shopName' => 'Bismillah Store', 'ownerName' => 'Asif Khan', 'phone' => '0300 1234567', 'method' => 'email', 'email' => 'asif@example.pk', 'password' => 'Password123!', 'password_confirmation' => 'Password123!'] as $field => $value) {
            if ($field !== 'businessCategory') {
                $form->set($field, $value);
            }
        }

        return $form;
    }

    public function test_only_the_chosen_groups_active_plans_are_offered_and_the_featured_one_is_picked(): void
    {
        $basic = $this->plan(BusinessGroup::Retail, 'Shop Basic');
        $featured = $this->plan(BusinessGroup::Retail, 'Shop Plus', ['is_featured' => true]);
        $this->plan(BusinessGroup::Retail, 'Shop Old', ['is_active' => false]);
        $this->plan(BusinessGroup::Food, 'Kitchen');

        Livewire::test('admin.shops.create')
            ->assertSeeHtml('data-plans-waiting')
            ->assertDontSee('Online seller (Daraz / social media)')
            ->set('businessGroup', 'retail')
            ->assertSet('planId', (string) $featured->id)
            ->assertSee('Shop Basic')->assertSee('Shop Plus')
            ->assertDontSee('Shop Old')->assertDontSee('Kitchen')
            ->assertDontSee('Reference only');

        // A plan of another group, or one switched off, is refused.
        $kitchen = Plan::where('name', 'Kitchen')->sole();
        $this->filled($basic)->set('planId', (string) $kitchen->id)->call('save')->assertHasErrors('planId');
        $this->filled($basic)->set('planId', (string) Plan::where('name', 'Shop Old')->sole()->id)->call('save')->assertHasErrors('planId');
        $this->assertSame(0, Shop::count());
    }

    public function test_a_plan_and_a_current_business_type_are_required(): void
    {
        $plan = $this->plan(BusinessGroup::Retail, 'Shop Basic');

        Livewire::test('admin.shops.create')
            ->set('shopName', 'No Plan Shop')->set('ownerName', 'Asif')->set('phone', '03001234567')->set('email', 'a@example.pk')
            ->set('password', 'Password123!')->set('password_confirmation', 'Password123!')
            ->call('save')
            ->assertHasErrors(['planId', 'businessCategory']);

        // The legacy type is no longer accepted, even posted directly.
        $this->filled($plan)->set('businessCategory', 'online_seller')->call('save')->assertHasErrors('businessCategory');

        $this->assertSame(0, Shop::count());
    }

    public function test_it_is_billed_exactly_like_a_signup(): void
    {
        $plan = $this->plan(BusinessGroup::Retail, 'Shop Basic', ['trial_days' => 10]);

        $this->filled($plan)->call('save')->assertHasNoErrors()->assertRedirect();

        $shop = Shop::where('name', 'Bismillah Store')->sole();
        $this->assertSame($plan->id, $shop->plan_id);
        $this->assertSame('inactive', $shop->subscription_status->value);
        $this->assertTrue((bool) $shop->auto_billing);
        $this->assertSame(now()->addDays(10)->toDateString(), $shop->trial_ends_at->toDateString());
        $this->assertSame('kiryana', $shop->business_category->value);

        $invoice = SubscriptionInvoice::where('shop_id', $shop->id)->sole();
        $this->assertSame('Shop Basic plan — created by HisabOKitab', $invoice->notes);
        $this->assertSame($this->admin->id, $invoice->created_by);
        $this->assertSame(1, SubscriptionPayment::where('subscription_invoice_id', $invoice->id)->count());

        // The admin made it: no new-signup alert to the platform inbox.
        Mail::assertNotQueued(NewSignupMail::class);
        Mail::assertNotSent(NewSignupMail::class);
        $this->assertTrue(Auth::user()->is($this->admin), 'the admin stays signed in as themselves');
    }

    public function test_the_owner_can_log_in_by_mobile_number(): void
    {
        $plan = $this->plan(BusinessGroup::Retail, 'Shop Basic');

        $this->filled($plan, ['method' => 'phone', 'email' => '', 'phone' => '0321-7654321'])->call('save')->assertHasNoErrors();

        $owner = User::where('phone', '923217654321')->sole();
        $this->assertNull($owner->email);
        $this->assertNotNull($owner->phone_verified_at);
        $this->assertTrue($owner->is_owner);

        Auth::logout();
        $this->assertTrue(Auth::attempt(['phone' => '923217654321', 'password' => 'Password123!']));

        // The same number can't be a second mobile login, and a bad number is refused.
        Auth::login($this->admin);
        $this->filled($plan, ['method' => 'phone', 'email' => '', 'phone' => '03217654321', 'shopName' => 'Second'])->call('save')->assertHasErrors('phone');
        $this->filled($plan, ['phone' => '12345', 'shopName' => 'Third'])->call('save')->assertHasErrors('phone');
        $this->filled($plan, ['method' => 'email', 'email' => '', 'shopName' => 'Fourth'])->call('save')->assertHasErrors('email');
    }

    public function test_the_login_is_emailed_with_the_password_and_never_queued(): void
    {
        $plan = $this->plan(BusinessGroup::Retail, 'Shop Basic');

        $this->filled($plan)->call('save')->assertHasNoErrors();

        Mail::assertNothingQueued();
        Mail::assertSent(ShopCreatedMail::class, function (ShopCreatedMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('asif@example.pk')
                && $mail->password === 'Password123!'
                && str_contains($html, 'Bismillah Store')
                && str_contains($html, 'asif@example.pk')
                && str_contains($html, 'Password123!');
        });

        // A mobile login with an email gets its number as the login.
        $this->filled($plan, ['method' => 'phone', 'phone' => '03331112222', 'email' => 'other@example.pk', 'shopName' => 'Mobile Login'])->call('save')->assertHasNoErrors();
        Mail::assertSent(ShopCreatedMail::class, fn (ShopCreatedMail $mail) => $mail->hasTo('other@example.pk') && $mail->loginWith() === '+92 333 1112222');
    }

    public function test_no_email_when_unticked_or_there_is_none(): void
    {
        $plan = $this->plan(BusinessGroup::Retail, 'Shop Basic');

        $this->filled($plan)->set('sendLoginDetails', false)->call('save')->assertHasNoErrors();
        $this->filled($plan, ['method' => 'phone', 'email' => '', 'phone' => '03451234567', 'shopName' => 'No Email'])->call('save')->assertHasNoErrors();

        $this->assertSame(2, Shop::count());
        Mail::assertNotSent(ShopCreatedMail::class);
    }

    public function test_a_group_with_no_plan_on_sale_cant_create_a_shop(): void
    {
        $this->plan(BusinessGroup::Retail, 'Shop Basic');

        Livewire::test('admin.shops.create')
            ->set('businessGroup', 'food')
            ->assertSeeHtml('data-no-plans')
            ->set('businessCategory', 'restaurant')
            ->set('shopName', 'Grill')->set('ownerName', 'Ahmed')->set('phone', '03001234567')->set('email', 'g@example.pk')
            ->set('password', 'Password123!')->set('password_confirmation', 'Password123!')
            ->call('save')
            ->assertHasErrors('planId');

        $this->assertSame(0, Shop::count());
    }
}
