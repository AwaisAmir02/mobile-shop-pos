<?php

namespace Tests\Feature;

use App\Enums\BusinessGroup;
use App\Enums\FeatureKey;
use App\Http\Controllers\Auth\SocialLoginController;
use App\Mail\VerificationCodeMail;
use App\Models\Plan;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The pricing pages and signup with business-type plans (pricing redesign S3,
 * 2026-12-02): /pricing picks a kind of business, /pricing/{group} shows its
 * plans (its own active ones, else the universal ones), and signup asks the
 * kind of business before the plan and accepts only a plan on offer to it.
 */
class PlanBusinessGroupSiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Plan::query()->delete();
        RateLimiter::clear('signup-attempt:127.0.0.1');
        RateLimiter::clear('signup-hour:127.0.0.1');
        RateLimiter::clear('signup-day:127.0.0.1');
    }

    protected function plan(string $name, ?BusinessGroup $group = null, float $price = 5000, array $attributes = []): Plan
    {
        return Plan::create($attributes + [
            'business_group' => $group,
            'name' => $name,
            'price' => $price,
            'billing_interval' => 'monthly',
            'features' => [],
            'limits' => [],
            'feature_flags' => [],
            'trial_days' => 15,
            'is_active' => true,
            'sort_order' => Plan::forGroup($group)->max('sort_order') + 1,
        ]);
    }

    /** The signup form filled in and submitted; returns the component (errors or the verify step). */
    protected function submitSignup(array $fields, array $mount = [])
    {
        $component = Livewire::test('signup.form', $mount);
        $this->travel(5)->seconds();
        Mail::fake();

        foreach ($fields + [
            'shopName' => 'Bright Future School',
            'ownerName' => 'Sana Iqbal',
            'phone' => '0300 1234567',
            'email' => 'sana@example.pk',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
        ] as $key => $value) {
            $component->set($key, $value);
        }

        return $component->call('submit');
    }

    protected function verify($component)
    {
        return $component->set('code', Mail::sent(VerificationCodeMail::class)->last()->code)->call('verify');
    }

    public function test_the_pricing_page_asks_the_kind_of_business_first_with_each_ones_lowest_price(): void
    {
        $this->plan('Starter', null, 4500);
        $this->plan('Business', null, 9500);
        $this->plan('Home Kitchen', BusinessGroup::Food, 3000);

        $page = $this->get('/pricing')->assertOk()->assertSee('What kind of business are you?');

        foreach (BusinessGroup::cases() as $group) {
            $page->assertSee('data-pricing-card="'.$group->slug().'"', false)
                ->assertSee('href="'.route('site.pricing.group', $group->slug()).'"', false);
        }

        $html = $page->getContent();
        $this->assertMatchesRegularExpression('#data-pricing-card="food".*?Rs 3,000#s', $html);
        $this->assertMatchesRegularExpression('#data-pricing-card="retail".*?Rs 4,500#s', $html);
        $page->assertDontSee('signup?plan=', false)->assertDontSee('>Business</h2>', false);
    }

    public function test_a_group_page_shows_its_own_active_plans_or_else_the_universal_ones(): void
    {
        $this->plan('Starter Universal', null, 4500);
        $this->plan('Kitchen Basic', BusinessGroup::Food, 3000);
        $this->plan('Kitchen Pro', BusinessGroup::Food, 7000);
        $this->plan('School Draft', BusinessGroup::Education, 2000, ['is_active' => false]);

        $this->get('/pricing/food')->assertOk()
            ->assertSeeInOrder(['Kitchen Basic', 'Rs 3,000', 'Kitchen Pro', 'Rs 7,000'])
            ->assertDontSee('Starter Universal')
            ->assertSee('These plans are made for food &amp; restaurants', false);

        $this->get('/pricing/education')->assertOk()
            ->assertSee('Starter Universal')
            ->assertDontSee('School Draft')
            ->assertSee('These are our standard plans, the same for every kind of business.');

        $this->get('/pricing/retail')->assertOk()->assertSee('Starter Universal')->assertDontSee('Kitchen Basic');
    }

    public function test_the_same_plan_name_sells_at_each_groups_own_price(): void
    {
        $this->plan('Business', BusinessGroup::Retail, 9500);
        $this->plan('Business', BusinessGroup::Education, 3500);

        $this->get('/pricing/retail')->assertSee('Rs 9,500')->assertDontSee('Rs 3,500');
        $this->get('/pricing/education')->assertSee('Rs 3,500')->assertDontSee('Rs 9,500');
    }

    public function test_a_universal_plan_shown_to_one_group_lists_only_what_that_group_uses(): void
    {
        $this->plan('Starter', null, 4500, ['feature_flags' => ['couriers' => true, 'result_alerts' => true, 'services' => true]]);

        $this->get('/pricing/education')
            ->assertSee(FeatureKey::ResultAlerts->label())
            ->assertDontSee('Courier booking')
            ->assertDontSee('Counter services (mobile shops)');

        $this->get('/pricing/online')
            ->assertSee('Courier booking')
            ->assertDontSee(FeatureKey::ResultAlerts->label());

        // Display only: the plan itself still switches every one of them on.
        $this->assertTrue(Plan::sole()->includes(FeatureKey::ResultAlerts));
    }

    public function test_group_pages_link_signup_with_the_group_and_only_known_groups_have_a_page(): void
    {
        $plan = $this->plan('Starter', null, 4500);

        $this->get('/pricing/services')->assertOk()
            ->assertSee(e(route('site.signup', ['plan' => $plan->id, 'group' => 'services'])), false)
            ->assertSee('aria-current="page"', false);

        $this->get('/pricing/service_trades')->assertNotFound();
        $this->get('/pricing/company')->assertNotFound();
    }

    public function test_the_sitemap_lists_every_groups_pricing_page_and_industry_pages_link_to_theirs(): void
    {
        $sitemap = $this->get(route('site.sitemap'))->assertOk();

        foreach (BusinessGroup::cases() as $group) {
            $sitemap->assertSee('<loc>'.route('site.pricing.group', $group->slug()).'</loc>', false);
        }

        $this->get('/industries/food-restaurants')->assertSee('href="'.route('site.pricing.group', 'food').'"', false);
        $this->get('/industries/bakeries-sweets')->assertSee('href="'.route('site.pricing.group', 'food').'"', false);
        $this->get('/industries/schools-academies')->assertSee('href="'.route('site.pricing.group', 'education').'"', false);
    }

    public function test_the_home_page_price_range_covers_every_plan_someone_can_sign_up_to(): void
    {
        $this->plan('Starter', null, 4500);
        $this->plan('Kitchen', BusinessGroup::Food, 2000);
        $this->plan('School Draft', BusinessGroup::Education, 1000, ['is_active' => false]);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('"lowPrice":2000', $html);
        $this->assertStringContainsString('"highPrice":4500', $html);
    }

    public function test_signup_lists_no_plan_until_the_kind_of_business_is_picked_then_that_groups_plans(): void
    {
        $this->plan('Starter Universal', null, 4500);
        $featured = $this->plan('Kitchen Pro', BusinessGroup::Food, 7000, ['is_featured' => true]);
        $this->plan('Kitchen Basic', BusinessGroup::Food, 3000);

        Livewire::test('signup.form')
            ->assertSee('data-plans-waiting', false)
            ->assertDontSee('Starter Universal')
            ->set('businessGroup', 'food')
            ->assertSet('planId', (string) $featured->id)
            ->assertSee('Kitchen Basic')
            ->assertDontSee('Starter Universal')
            ->set('businessGroup', 'retail')
            ->assertSee('Starter Universal')
            ->assertDontSee('Kitchen Basic')
            ->assertSet('planId', (string) Plan::where('name', 'Starter Universal')->value('id'));
    }

    public function test_a_pricing_page_link_starts_signup_on_its_group_and_plan(): void
    {
        $universal = $this->plan('Starter', null, 4500);
        $this->plan('Growth', null, 6500, ['is_featured' => true]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);

        Livewire::test('signup.form', ['plan' => (string) $kitchen->id])
            ->assertSet('businessGroup', 'food')
            ->assertSet('planId', (string) $kitchen->id);

        Livewire::test('signup.form', ['plan' => (string) $universal->id, 'group' => 'education'])
            ->assertSet('businessGroup', 'education')
            ->assertSet('planId', (string) $universal->id);

        // A universal plan picked before the kind of business survives the pick.
        Livewire::test('signup.form', ['plan' => (string) $universal->id])
            ->assertSet('businessGroup', '')
            ->assertSet('planId', (string) $universal->id)
            ->set('businessCategory', 'kiryana')
            ->assertSet('planId', (string) $universal->id);

        $this->get(route('site.signup', ['plan' => $kitchen->id, 'group' => 'food']))->assertOk()->assertSee('Kitchen');
    }

    public function test_a_school_signs_up_on_a_school_plan_and_cannot_take_another_groups_plan(): void
    {
        $this->plan('Starter', null, 4500);
        $school = $this->plan('Business', BusinessGroup::Education, 3500, ['trial_days' => 10]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);

        $this->submitSignup(['businessCategory' => 'school', 'planId' => (string) $kitchen->id])
            ->assertHasErrors(['planId']);

        $component = $this->submitSignup(['businessCategory' => 'school', 'planId' => (string) $school->id])->assertHasNoErrors();
        $this->verify($component)->assertHasNoErrors();

        $shop = Shop::sole();
        $this->assertSame($school->id, $shop->plan_id);
        $this->assertSame('school', $shop->business_category->value);
        $this->assertTrue($shop->auto_billing);
        $this->assertSame(10, (int) round(now()->diffInDays($shop->trial_ends_at)));
    }

    public function test_a_plan_hidden_while_the_code_was_on_its_way_is_refused_and_no_shop_is_made(): void
    {
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);
        $this->plan('Starter', null, 4500);

        $component = $this->submitSignup(['businessCategory' => 'restaurant', 'planId' => (string) $kitchen->id])->assertHasNoErrors();
        $kitchen->update(['is_active' => false]);

        $this->verify($component)->assertHasErrors(['form']);
        $this->assertSame(0, Shop::count());
        $this->assertSame(0, User::count());
    }

    public function test_social_signup_completes_on_the_group_plan_and_refuses_another_groups(): void
    {
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);
        $this->plan('Starter', null, 4500);
        session([SocialLoginController::PENDING_KEY => ['provider' => 'google', 'provider_user_id' => 'g-1', 'email' => 'chef@example.pk', 'name' => 'Ali Chef']]);

        $component = Livewire::test('signup.complete', ['plan' => (string) $kitchen->id])
            ->assertSet('businessGroup', 'food')
            ->assertSet('planId', (string) $kitchen->id)
            ->set('shopName', 'Ali Kitchen')
            ->set('phone', '0321 5556667')
            ->set('businessCategory', 'kiryana')
            ->set('planId', (string) $kitchen->id)
            ->call('submit')
            ->assertHasErrors(['planId']);

        $component->set('businessCategory', 'restaurant')->set('planId', (string) $kitchen->id)->call('submit')->assertHasNoErrors();

        $this->assertSame($kitchen->id, Shop::sole()->plan_id);
    }
}
