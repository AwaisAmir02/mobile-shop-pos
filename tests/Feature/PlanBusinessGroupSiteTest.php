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
 * 2026-12-02; one page with a picker since 2026-12-18): /pricing/{group} opens
 * on that kind's own active plans (no universal plans any more), and signup asks the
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
            'sort_order' => Plan::where('business_group', $group?->value)->max('sort_order') + 1,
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

    /** One group's panel on the single pricing page (B7, 2026-12-18). */
    protected function panel(string $html, BusinessGroup $group): string
    {
        return str($html)->after('data-pricing-panel="'.$group->slug().'"')->before('data-pricing-panel=')->toString();
    }

    public function test_one_pricing_page_picks_the_kind_of_business_and_shows_each_ones_own_plans(): void
    {
        $this->plan('Starter', BusinessGroup::Retail, 4500);
        $this->plan('Home Kitchen', BusinessGroup::Food, 3000);

        $page = $this->get('/pricing')->assertOk()->assertSee('Your kind of business');

        foreach (BusinessGroup::cases() as $group) {
            $page->assertSee('<option value="'.$group->slug().'" data-url="'.route('site.pricing.group', $group->slug()).'"', false)
                ->assertSee('data-pricing-panel="'.$group->slug().'"', false);
        }

        $html = $page->getContent();
        $this->assertStringContainsString('Rs 3,000', $this->panel($html, BusinessGroup::Food));
        $this->assertStringNotContainsString('Rs 4,500', $this->panel($html, BusinessGroup::Food));
        $this->assertStringContainsString('Rs 4,500', $this->panel($html, BusinessGroup::Retail));
        $this->assertStringContainsString('Plans are being updated', $this->panel($html, BusinessGroup::Education));
    }

    public function test_a_group_shows_only_its_own_active_plans(): void
    {
        $this->plan('Starter Retail', BusinessGroup::Retail, 4500);
        $this->plan('Kitchen Basic', BusinessGroup::Food, 3000);
        $this->plan('Kitchen Pro', BusinessGroup::Food, 7000);
        $this->plan('School Draft', BusinessGroup::Education, 2000, ['is_active' => false]);
        $this->plan('No group', null, 1000);

        $html = $this->get('/pricing/food')->assertOk()->getContent();
        $food = $this->panel($html, BusinessGroup::Food);
        $this->assertMatchesRegularExpression('#Kitchen Basic.*Rs 3,000.*Kitchen Pro.*Rs 7,000#s', $food);
        $this->assertStringNotContainsString('Starter Retail', $food);
        $this->assertStringContainsString('These plans are made for food &amp; restaurants', $food);

        $education = $this->panel($html, BusinessGroup::Education);
        $this->assertStringNotContainsString('School Draft', $education);
        $this->assertStringContainsString('Plans are being updated', $education);

        $this->assertStringNotContainsString('No group', $html, 'A plan with no group is shown nowhere.');
    }

    public function test_the_same_plan_name_sells_at_each_groups_own_price(): void
    {
        $this->plan('Business', BusinessGroup::Retail, 9500);
        $this->plan('Business', BusinessGroup::Education, 3500);

        $html = $this->get('/pricing/retail')->getContent();
        $this->assertStringContainsString('Rs 9,500', $this->panel($html, BusinessGroup::Retail));
        $this->assertStringNotContainsString('Rs 3,500', $this->panel($html, BusinessGroup::Retail));
        $this->assertStringContainsString('Rs 3,500', $this->panel($html, BusinessGroup::Education));
        $this->assertStringNotContainsString('Rs 9,500', $this->panel($html, BusinessGroup::Education));
    }

    public function test_a_groups_plan_lists_only_what_that_group_uses(): void
    {
        $this->plan('Campus', BusinessGroup::Education, 4500, ['feature_flags' => ['couriers' => true, 'result_alerts' => true, 'services' => true]]);
        $this->plan('Seller', BusinessGroup::Online, 4500, ['feature_flags' => ['couriers' => true]]);

        $html = $this->get('/pricing')->getContent();
        $education = $this->panel($html, BusinessGroup::Education);
        $this->assertStringContainsString(FeatureKey::ResultAlerts->label(), $education);
        $this->assertStringNotContainsString('Courier booking', $education);
        $this->assertStringNotContainsString('Counter services (mobile shops)', $education);

        $online = $this->panel($html, BusinessGroup::Online);
        $this->assertStringContainsString('Courier booking', $online);
        $this->assertStringNotContainsString(FeatureKey::ResultAlerts->label(), $online);

        // A group plan keeps only its own group's features (Plan::booted).
        $this->assertArrayNotHasKey('couriers', Plan::where('name', 'Campus')->sole()->feature_flags);
    }

    /** The plan line whose text has $label, from its <li> to its </li>. */
    protected function line(string $panel, string $label): string
    {
        $start = strrpos(str($panel)->before($label)->toString(), '<li');
        $this->assertNotFalse($start, "No line for {$label}");

        return str(substr($panel, $start))->before('</li>')->toString();
    }

    public function test_a_type_picker_marks_each_plan_line_with_the_types_it_is_for(): void
    {
        $this->plan('Factory', BusinessGroup::Company, 9000);
        $this->plan('Workshop', BusinessGroup::RepairCentres, 3000);
        $this->plan('Seller', BusinessGroup::Online, 4500);
        $this->plan('Shop', BusinessGroup::Retail, 3000);

        $html = $this->get('/pricing/company')->assertOk()->assertSee('Your business type')->getContent();

        // A picker for a group whose lines differ by type: "All types" first, then the group's types.
        $picker = str($html)->after('data-pricing-type-picker="company"')->before('</select>')->toString();
        $this->assertStringContainsString('<option value="">All types</option>', $picker);
        foreach (BusinessGroup::Company->signupCases() as $type) {
            $this->assertStringContainsString('<option value="'.$type->value.'">'.e($type->label()).'</option>', $picker);
        }

        // Each line carries the same types its "(for …)" names; a line for every type carries none.
        $company = $this->panel($html, BusinessGroup::Company);
        $this->assertStringContainsString('data-audience="manufacturer"', $this->line($company, 'Production, work orders &amp; job work (for manufacturers)'));
        $this->assertStringContainsString('data-audience="agency"', $this->line($company, 'Projects billed by milestone (for agencies)'));
        $this->assertStringContainsString('data-audience="manufacturer trading_company"', $this->line($company, 'Quality inspections &amp; problem log (for manufacturers and importers)'));
        $this->assertStringNotContainsString('data-audience', $this->line($company, 'Tax withheld by clients'));

        // Retail's counter services line says "(mobile shops)" on the site, so it is theirs.
        $retail = $this->panel($html, BusinessGroup::Retail);
        $this->assertStringContainsString('data-audience="mobile_electronics"', $this->line($retail, 'Counter services (mobile shops)'));

        // No picker where there is one type (repair) or every line is for every type (online).
        $this->assertStringNotContainsString('data-pricing-type-picker="repair"', $html);
        $this->assertStringNotContainsString('data-pricing-type-picker="online"', $html);
        $this->assertStringNotContainsString('data-audience', $this->panel($html, BusinessGroup::Online));
    }

    public function test_group_pages_link_signup_with_the_group_and_only_known_groups_have_a_page(): void
    {
        $plan = $this->plan('Studio', BusinessGroup::SalonFitness, 4500);

        $this->get('/pricing/salon-gym')->assertOk()
            ->assertSee(e(route('site.signup', ['plan' => $plan->id, 'group' => 'salon-gym'])), false);

        $this->get('/pricing/services')->assertRedirect('/pricing/salon-gym');
        $this->get('/pricing/service_trades')->assertNotFound();
        $this->get('/pricing/clinic')->assertNotFound();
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
        $this->plan('Starter', BusinessGroup::Retail, 4500);
        $this->plan('Kitchen', BusinessGroup::Food, 2000);
        $this->plan('School Draft', BusinessGroup::Education, 1000, ['is_active' => false]);
        $this->plan('No group', null, 500);

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('"lowPrice":2000', $html);
        $this->assertStringContainsString('"highPrice":4500', $html);
    }

    public function test_signup_lists_no_plan_until_the_kind_of_business_is_picked_then_that_groups_plans(): void
    {
        $this->plan('Starter Retail', BusinessGroup::Retail, 4500);
        $featured = $this->plan('Kitchen Pro', BusinessGroup::Food, 7000, ['is_featured' => true]);
        $this->plan('Kitchen Basic', BusinessGroup::Food, 3000);

        Livewire::test('signup.form')
            ->assertSee('data-plans-waiting', false)
            ->assertDontSee('Starter Retail')
            ->set('businessGroup', 'food')
            ->assertSet('planId', (string) $featured->id)
            ->assertSee('Kitchen Basic')
            ->assertDontSee('Starter Retail')
            ->set('businessGroup', 'retail')
            ->assertSee('Starter Retail')
            ->assertDontSee('Kitchen Basic')
            ->assertSet('planId', (string) Plan::where('name', 'Starter Retail')->value('id'));
    }

    public function test_a_pricing_page_link_starts_signup_on_its_group_and_plan(): void
    {
        $retail = $this->plan('Starter', BusinessGroup::Retail, 4500, ['is_featured' => true]);
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);
        $campus = $this->plan('Campus', BusinessGroup::Education, 2500);

        Livewire::test('signup.form', ['plan' => (string) $kitchen->id])
            ->assertSet('businessGroup', 'food')
            ->assertSet('planId', (string) $kitchen->id);

        // The plan's own group wins over a group in the link.
        Livewire::test('signup.form', ['plan' => (string) $kitchen->id, 'group' => 'education'])
            ->assertSet('businessGroup', 'food')
            ->assertSet('planId', (string) $kitchen->id);

        Livewire::test('signup.form', ['group' => 'education'])
            ->assertSet('businessGroup', 'education')
            ->assertSet('planId', (string) $campus->id);

        // Picking another kind of business swaps in that kind's plan.
        Livewire::test('signup.form', ['plan' => (string) $kitchen->id])
            ->set('businessCategory', 'kiryana')
            ->assertSet('planId', (string) $retail->id);

        $this->get(route('site.signup', ['plan' => $kitchen->id, 'group' => 'food']))->assertOk()->assertSee('Kitchen');
    }

    public function test_a_school_signs_up_on_a_school_plan_and_cannot_take_another_groups_plan(): void
    {
        $this->plan('Starter', BusinessGroup::Retail, 4500);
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
        $this->plan('Starter', BusinessGroup::Retail, 4500);

        $component = $this->submitSignup(['businessCategory' => 'restaurant', 'planId' => (string) $kitchen->id])->assertHasNoErrors();
        $kitchen->update(['is_active' => false]);

        $this->verify($component)->assertHasErrors(['form']);
        $this->assertSame(0, Shop::count());
        $this->assertSame(0, User::count());
    }

    public function test_social_signup_completes_on_the_group_plan_and_refuses_another_groups(): void
    {
        $kitchen = $this->plan('Kitchen', BusinessGroup::Food, 3000);
        $this->plan('Starter', BusinessGroup::Retail, 4500);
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
