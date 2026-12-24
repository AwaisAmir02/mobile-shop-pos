<?php

namespace Tests\Feature;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Support\SiteFeatures;
use App\Support\SiteIndustries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteFeaturePagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feature_pages_exist_in_the_agreed_order_and_unknown_slugs_404(): void
    {
        $this->assertSame(
            ['pos', 'returns-exchange', 'stock', 'purchase-orders', 'udhaar', 'cash-balances', 'reports', 'double-entry-ledger', 'payroll', 'multi-branch', 'online-store', 'courier-booking', 'whatsapp-ordering', 'social-posting', 'meta-ads'],
            SiteFeatures::slugs(),
        );

        foreach (SiteFeatures::all() as $slug => $feature) {
            $response = $this->get('/features/'.$slug)->assertOk();
            $response->assertSee($feature['title']);
            foreach ($feature['items'] as [, $title]) {
                $response->assertSee($title);
            }
            $response->assertSee('Related features');
            foreach ($feature['related'] as $related) {
                $response->assertSee('href="'.route('site.feature', $related).'"', false);
            }
        }

        $this->get('/features/party-ledger')->assertNotFound();
        $this->get('/features/nope')->assertNotFound();
    }

    public function test_every_site_page_has_the_features_dropdown_and_mobile_list(): void
    {
        foreach (['/', '/features', '/pricing', '/about', '/contact', '/features/udhaar'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString('id="site-features-menu"', $html, $path);
            $this->assertStringContainsString('id="site-mobile-features"', $html, $path);
            $this->assertStringContainsString('aria-label="Show all features"', $html, $path);

            foreach (SiteFeatures::slugs() as $slug) {
                // Once in the desktop dropdown and once in the mobile list.
                $this->assertGreaterThanOrEqual(2, substr_count($html, 'href="'.route('site.feature', $slug).'"'), "$path → $slug");
            }
        }
    }

    public function test_features_is_highlighted_on_the_overview_and_every_feature_page(): void
    {
        $activePill = '#<div class="flex items-center rounded-full transition-colors bg-brand-50 text-brand-700"#';

        foreach (['/features', '/features/meta-ads'] as $path) {
            $this->assertMatchesRegularExpression($activePill, $this->get($path)->getContent(), $path);
        }

        $this->assertMatchesRegularExpression(
            '#href="'.preg_quote(route('site.feature', 'meta-ads'), '#').'" class="[^"]*bg-brand-50"\s+aria-current="page"#',
            $this->get('/features/meta-ads')->getContent(),
        );

        $this->assertDoesNotMatchRegularExpression($activePill, $this->get('/pricing')->getContent());
    }

    public function test_the_overview_links_to_every_page_and_keeps_the_old_anchors(): void
    {
        $response = $this->get('/features')->assertOk();

        foreach (SiteFeatures::all() as $slug => $feature) {
            $response->assertSee('id="'.$feature['anchor'].'" href="'.route('site.feature', $slug).'"', false);
            $response->assertSee($feature['summary']);
        }

        foreach (['counter', 'stock', 'udhaar', 'services', 'whatsapp', 'marketing', 'control'] as $oldAnchor) {
            $response->assertSee('id="'.$oldAnchor.'"', false);
        }

        $response->assertSee('Your shop, your rules');
    }

    public function test_party_ledger_stays_a_one_liner_on_stock_and_udhaar_and_no_unreleased_whatsapp_features_appear(): void
    {
        foreach (['/features/stock', '/features/udhaar'] as $path) {
            $this->get($path)->assertSee('Know what you owe each supplier and what each party owes you.');
        }

        $text = strtolower(strip_tags($this->get('/features/whatsapp-ordering')->getContent()));
        foreach (['cash on delivery', 'payment screenshot', 'sub-categor', 'delivery address', 'welcome message'] as $unreleased) {
            $this->assertStringNotContainsString($unreleased, $text);
        }
    }

    public function test_every_business_group_and_business_type_has_its_page(): void
    {
        $this->assertSame(['retail-shops', 'wholesale-distribution', 'online-sellers', 'salon-gym-fitness', 'repair-service-centres', 'schools-academies', 'food-restaurants', 'companies-agencies', 'courier-logistics', 'hospitals-clinics'], SiteIndustries::groupSlugs());
        $this->assertSame(
            ['mobile-shop', 'pharmacy', 'kiryana-store', 'clothing-shoes', 'wholesaler', 'trader', 'distributor', 'social-seller', 'daraz-seller', 'online-brand', 'salon', 'spa', 'gym', 'personal-training', 'repair-workshop', 'school', 'college', 'academy', 'restaurants', 'home-kitchens', 'bakeries-sweets', 'catering-events', 'manufacturers', 'importers-trading', 'agencies', 'local-courier', 'courier-network', 'clinic', 'hospital'],
            SiteIndustries::pageSlugs(),
        );
        $this->assertSame([...SiteIndustries::groupSlugs(), ...SiteIndustries::pageSlugs()], SiteIndustries::slugs());

        // One overview per business group, in the enum's order.
        $groupSlugs = collect(SiteIndustries::groups())->mapWithKeys(fn (array $group, string $slug) => [$group['group']->value => $slug]);
        $this->assertSame(array_map(fn (BusinessGroup $group) => $group->value, BusinessGroup::cases()), $groupSlugs->keys()->all());

        // One page per signup business type except "Other shop", filed under that type's own group.
        $covered = [];
        foreach (SiteIndustries::all() as $slug => $page) {
            $this->assertSame($groupSlugs[$page['category']->group()->value], $page['group'], $slug);
            $covered[] = $page['category']->value;
        }
        $signup = array_diff(BusinessGroup::signupValues(), [BusinessCategory::Other->value]);
        $this->assertEqualsCanonicalizing(array_values($signup), $covered);
        $this->assertSame(array_unique($covered), $covered);
    }

    public function test_trades_run_together_link_each_other_both_ways(): void
    {
        foreach (SiteIndustries::all() as $slug => $page) {
            $partner = SiteIndustries::partnerOf($slug);
            $this->assertSame($page['category']->combinesWith() !== [], $partner !== null, $slug);
            $this->assertSame($partner !== null, isset($page['pair']), "$slug has pair copy only when it has a partner");
            if ($partner !== null) {
                // Both ways; a restaurant pairs with a bakery and a caterer, so it is one of the partner's partners.
                $this->assertContains($slug, SiteIndustries::partnersOf($partner));
                $this->get('/industries/'.$slug)->assertSee($page['pair'][0])->assertSee('href="'.route('site.industry', $partner).'"', false);
            }
        }

        $this->assertSame('spa', SiteIndustries::partnerOf('salon'));
        $this->assertSame('personal-training', SiteIndustries::partnerOf('gym'));
        $this->get('/industries/salon-gym-fitness')->assertSee('Runs together with Spas')->assertSee('Runs together with Gyms');

        // School ↔ Academy, and a restaurant with both of its partners on its own page and its group card.
        $this->assertSame(['academy'], SiteIndustries::partnersOf('school'));
        $this->assertSame(['school'], SiteIndustries::partnersOf('academy'));
        $this->assertSame([], SiteIndustries::partnersOf('college'));
        $this->assertSame(['bakeries-sweets', 'catering-events'], SiteIndustries::partnersOf('restaurants'));
        $this->get('/industries/restaurants')
            ->assertSee('href="'.route('site.industry', 'bakeries-sweets').'" class="inline-flex items-center gap-1.5', false)
            ->assertSee('href="'.route('site.industry', 'catering-events').'" class="inline-flex items-center gap-1.5', false)
            ->assertSee('See Bakeries &amp; Sweet Shops', false)
            ->assertSee('See Catering &amp; Events', false);
        $this->get('/industries/food-restaurants')->assertSee('Runs together with Bakeries or Caterers')->assertSee('Runs together with Restaurants');
        $this->get('/industries/schools-academies')->assertSee('Runs together with Academies')->assertSee('Runs together with Schools');
    }

    public function test_each_business_type_page_shows_its_features_under_its_group(): void
    {
        foreach (SiteIndustries::all() as $slug => $page) {
            $group = SiteIndustries::findGroup($page['group']);
            $response = $this->get('/industries/'.$slug)->assertOk();
            $response->assertSee($page['title']);
            foreach ($page['items'] as [, $title]) {
                $response->assertSee($title);
            }
            $response->assertSee('href="'.route('site.industry', $page['group']).'"', false);
            $response->assertSee('All industries');
            $response->assertSee('href="'.route('site.industries').'"', false);
            foreach ($page['related'] as $related) {
                $this->assertNotNull(SiteFeatures::find($related), "$slug relates to unknown feature $related");
                $response->assertSee('href="'.route('site.feature', $related).'"', false);
            }
            foreach (array_keys(SiteIndustries::pagesIn($page['group'])) as $sibling) {
                $response->assertSee('href="'.route('site.industry', $sibling).'"', false);
            }

            preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $json);
            $breadcrumbs = collect(json_decode($json[1], true)['@graph'])->firstWhere('@type', 'BreadcrumbList');
            $this->assertSame(['Home', 'Industries', $group['name'], $page['name']], array_column($breadcrumbs['itemListElement'], 'name'), $slug);
        }

        // Clothing leans on variants and measured items, which are off until switched on, so the page says so.
        $this->get('/industries/clothing-shoes')->assertSee('role="note"', false)->assertSee('free features we switch on for your shop');

        foreach (['bakery', 'wholesale', 'clinics', 'mobile-shop-services', 'nope'] as $unknown) {
            $this->get('/industries/'.$unknown)->assertNotFound();
        }
    }

    public function test_each_group_page_lists_its_business_types_and_what_they_all_get(): void
    {
        foreach (SiteIndustries::groups() as $groupSlug => $group) {
            $response = $this->get('/industries/'.$groupSlug)->assertOk()->assertSee($group['title'])->assertSee($group['shared_title']);

            foreach (SiteIndustries::pagesIn($groupSlug) as $slug => $page) {
                $response->assertSee('href="'.route('site.industry', $slug).'"', false)->assertSee($page['summary']);
            }
            foreach ($group['items'] as [, $title]) {
                $response->assertSee($title);
            }
            foreach ($group['related'] as $related) {
                $this->assertNotNull(SiteFeatures::find($related), "$groupSlug relates to unknown feature $related");
                $response->assertSee('href="'.route('site.feature', $related).'"', false);
            }
            foreach (array_diff(SiteIndustries::groupSlugs(), [$groupSlug]) as $other) {
                $response->assertSee('href="'.route('site.industry', $other).'"', false);
            }

            preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $json);
            $breadcrumbs = collect(json_decode($json[1], true)['@graph'])->firstWhere('@type', 'BreadcrumbList');
            $this->assertSame(['Home', 'Industries', $group['name']], array_column($breadcrumbs['itemListElement'], 'name'), $groupSlug);
        }
    }

    public function test_groups_not_yet_proven_on_live_shops_say_new_on_every_page(): void
    {
        // Company is not yet live (owner, 2026-12-07) and no courier has used its tools yet (2026-12-21); their pages all say New.
        foreach (['companies-agencies', 'courier-logistics'] as $new) {
            $group = SiteIndustries::findGroup($new);
            $this->assertSame('New', $group['badge']);
            $this->get('/industries/'.$new)->assertSee('role="note"', false)->assertSee($group['notice']);
            foreach (SiteIndustries::pagesIn($new) as $slug => $page) {
                $this->assertSame('New', $page['badge'], $slug);
                $this->get('/industries/'.$slug)->assertSee('role="note"', false)->assertSee($page['notice']);
            }
        }

        // Online, Services, Schools and Food are live (owner, 2026-12-07): no New badge and no
        // "rolling out" wording, but each keeps a plain note for the parts still untried on real accounts or hardware.
        foreach (['online-sellers', 'salon-gym-fitness', 'repair-service-centres', 'schools-academies', 'food-restaurants'] as $groupSlug) {
            $group = SiteIndustries::findGroup($groupSlug);
            $this->assertArrayNotHasKey('badge', $group, $groupSlug);
            $this->get('/industries/'.$groupSlug)->assertSee('role="note"', false)->assertSee($group['notice'])->assertDontSee('rolling out');

            foreach (SiteIndustries::pagesIn($groupSlug) as $slug => $page) {
                $this->assertArrayNotHasKey('badge', $page, $slug);
                $this->assertStringStartsNotWith('New', $page['notice'], $slug);
                $this->get('/industries/'.$slug)->assertSee('role="note"', false)->assertSee($page['notice'])->assertDontSee('rolling out');
            }
        }
        foreach (SiteIndustries::menu() as $column) {
            $this->assertSame(in_array($column['slug'], ['companies-agencies', 'courier-logistics', 'hospitals-clinics'], true) ? 'New' : null, $column['badge'], $column['slug']);
        }

        // Pages whose own risk is specific say so in their own words.
        $this->get('/industries/daraz-seller')->assertSee('haven’t been run on a real seller’s file yet');
        $this->get('/industries/gym')->assertSee('It hasn’t run on a real device yet');
        $this->get('/industries/online-brand')->assertSee('haven’t connected a live store yet');
        $this->get('/industries/school')->assertSee('Fingerprint check-in hasn’t run on a real device yet');
        $this->get('/industries/restaurants')->assertSee('The Windows print agent hasn’t run on a real kitchen printer yet')->assertSee('aren’t connected to us yet');

        foreach (['retail-shops', 'wholesale-distribution'] as $groupSlug) {
            $this->get('/industries/'.$groupSlug)->assertDontSee('role="note"', false);
        }
        $this->get('/industries/distributor')->assertDontSee('role="note"', false);
    }

    public function test_no_industry_page_claims_what_is_not_built(): void
    {
        foreach (SiteIndustries::slugs() as $slug) {
            $text = strtolower(html_entity_decode(strip_tags($this->get('/industries/'.$slug)->getContent())));
            // Restaurants and catering are built (Food group); a tax-authority link and a live foodpanda connection are not.
            foreach (['order booker app', 'order-booker app', 'booker app', 'van sales', 'gps', 'fbr integration', 'pra integration', 'e-invoicing', 'foodpanda integration', 'connected to foodpanda'] as $claim) {
                $this->assertStringNotContainsString($claim, $text, "/industries/$slug claims “{$claim}”");
            }
        }

        // The distributor page states what's left plainly instead.
        $this->get('/industries/distributor')->assertSee('Order booker’s phone')->assertSee('Van stock count')
            ->assertSee('a van’s load is a count, not a stock move')->assertDontSee('There’s no order-booker mobile app');
    }

    /**
     * Food and Education copy, wherever it appears on the site, describes only what is built: no tax-authority
     * link or compliance (food tax uses the shop's own rates), no food-safety badge, no live delivery-app
     * partnership, no legal pages that don't exist, and none of the parts left for later.
     */
    public function test_food_and_education_copy_claims_only_what_is_built(): void
    {
        $paths = ['/', '/features', '/industries', '/pricing', '/about'];
        foreach (SiteIndustries::slugs() as $slug) {
            $paths[] = '/industries/'.$slug;
        }
        foreach (array_keys(SiteFeatures::all()) as $slug) {
            $paths[] = '/features/'.$slug;
        }

        $claims = [
            // Tax: bills are sent once the shop connects, but nothing is certified, compliant or integrator-run by us.
            'compliant', 'compliance', 'certified', 'certification', 'approved by', 'fiscal', 'e-invoicing', 'e-invoice',
            'fbr integrat', 'pra integrat', 'srb integrat', 'kpra integrat', 'fbr-integrated', 'pra-integrated', 'tax-ready', 'pos id',
            // Food safety: allergen notes are the shop's own words.
            'food safety', 'food-safety', 'pfa', 'halal certif', 'allergen-free', 'allergen checked',
            // Delivery apps: the connection exists, no app has connected yet.
            'foodpanda integration', 'connected to foodpanda', 'foodpanda partner', 'official foodpanda', 'live on foodpanda', 'syncs with foodpanda', 'cheetay integration', 'bykea integration',
            // Not built yet.
            'pay online on the order page', 'offline mode', '1bill', 'menu sync', 'self-booking',
            'import students', 'student import',
            // The Terms and Privacy pages are general and not lawyer-reviewed: nothing claims more.
            'gdpr', 'dpa ', 'hipaa', 'lawyer-approved', 'legally reviewed',
        ];

        foreach ($paths as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $text = strtolower(html_entity_decode(strip_tags($html)));
            foreach ($claims as $claim) {
                $this->assertStringNotContainsString($claim, $text, "$path claims “{$claim}”");
            }
            // Every page links the Terms and Privacy pages from its footer (LegalPagesTest has the rest).
            $this->assertStringContainsString(route('site.privacy'), $html, "$path has no privacy link");
            $this->assertStringContainsString(route('site.terms'), $html, "$path has no terms link");
        }

        // Where a gap matters, the page says so plainly instead.
        $this->get('/industries/food-restaurants')
            ->assertSee('Connect PRA, SRB or KPRA with the credentials they give you')
            ->assertSee('Delivery apps such as foodpanda aren’t connected to us yet');
        $this->get('/')->assertSee('Does it send my bills to FBR, PRA, SRB or KPRA?')
            ->assertSee('PRAL or another licensed integrator you appoint')->assertSee('don’t let a software company like us request or hold one')
            ->assertDontSee('doesn’t file anything with');
        $this->get('/industries/home-kitchens')->assertSee('Customers pay cash on delivery or at pickup for now');
        // Companies: tax at the shop's own rates. P2 is built (2026-12-07): what's still by hand is named,
        // the plan gates are said, and importers aren't promised the Wholesale group's trade prices.
        $this->get('/industries/companies-agencies')->assertSee('FBR’s rules don’t let us request one for you')
            ->assertSee('come with plans that include purchase orders')->assertSee('come with plans that include payroll');
        $this->get('/industries/importers-trading')
            ->assertSee('Import shipments')->assertSee('Landed cost')->assertSee('Foreign-currency purchases')
            ->assertSee('they’re never fetched automatically')->assertSee('Returning imported stock to a supplier is in rupees')
            ->assertDontSee('Wholesale rates')->assertDontSee('aren’t built yet');
        $this->get('/industries/agencies')->assertSee('Timesheets')->assertSee('Project profit')
            ->assertSee('Hourly billing')->assertSee('Nothing over is charged by itself')->assertDontSee('isn’t built')
            ->assertSee('Proposals accepted online')->assertSee('Task board')->assertSee('Files &amp; client approval', false)->assertSee('Client portal')->assertDontSee('come next');
        $this->get('/industries/manufacturers')->assertSee('Work orders')->assertSee('Job work')->assertSee('Rejects with reasons');

        // Sales tax for every business but food and schools, at its own rates.
        $this->get('/industries/wholesale-distribution')->assertSee('Sales tax on the invoice');
        $this->get('/features/pos')->assertSee('Sales tax at your rates')->assertSee('each taxed bill is sent to them with their invoice number and QR code');
        foreach (['/industries', '/features', ...array_map(fn ($slug) => '/industries/'.$slug, SiteIndustries::slugs())] as $path) {
            $this->get($path)->assertDontSee('comes next')->assertDontSee('come next');
        }

        // Plan-gated parts say which plans: payroll, result alerts and the online store connection.
        $this->get('/industries/schools-academies')->assertSee('paid through payroll on plans that include it')->assertSee('On plans that include result alerts');
        $this->get('/industries/food-restaurants')->assertSee('On plans with the online store connection');
        $this->get('/industries/home-kitchens')->assertSee('On plans with the online store connection');

        // The own-website round is on the capability page too.
        $this->get('/features/online-store')->assertSee('An order page we host')->assertSee('Menus for restaurants');
    }

    /**
     * Enquiries and purchase suggestions (2026-12-08) appear only where those sub-types have them,
     * each marked New, purchase orders' plan gate said, and the catering page's own enquiry copy untouched.
     */
    public function test_enquiries_and_purchase_suggestions_are_new_only_where_they_are_built(): void
    {
        $expected = [
            'companies-agencies' => ['Enquiries'],
            'manufacturers' => ['Enquiries', 'Purchase suggestions', 'Warehouse bins & pick lists', 'Stock counts', 'Inspection on arrival', 'Checks when made', 'Defect rates & problem log', 'Work centres & routings', 'Capacity load', 'Machine maintenance'],
            'importers-trading' => ['Warehouse bins & pick lists', 'Stock counts', 'Reorder levels per branch', 'Inspection on arrival', 'Defect rates & problem log'],
            'agencies' => ['Enquiries'],
            'distributor' => ['Enquiries from new shops', 'Purchase suggestions'],
            'schools-academies' => ['Admission enquiries'],
            'food-restaurants' => ['Purchase suggestions for bakeries and caterers'],
        ];

        foreach (SiteIndustries::slugs() as $slug) {
            $html = $this->get('/industries/'.$slug)->assertOk()->getContent();
            $titles = $expected[$slug] ?? [];
            $this->assertSame(count($titles), substr_count($html, 'data-new-item'), $slug);
            foreach ($titles as $title) {
                $this->assertMatchesRegularExpression('#>'.preg_quote(e($title), '#').'<span [^>]*data-new-item>New</span>#', $html, "$slug: $title");
            }
        }

        // Where ordering is mentioned, so is the plan that has purchase orders.
        $this->get('/industries/manufacturers')->assertSee('On plans that include purchase orders');
        $this->get('/industries/food-restaurants')->assertSee('On plans that include purchase orders')->assertDontSee('Admission enquiries');
        $this->get('/industries/schools-academies')->assertSee('admission enquiries, bulk fee vouchers', false);

        // A caterer's enquiry stage is its own, described as before.
        $this->get('/industries/catering-events')->assertSee('event enquiries, quotes with menu options per head', false)->assertDontSee('data-new-item', false);
    }

    public function test_every_industry_icon_is_drawn_and_education_and_food_have_their_own(): void
    {
        $source = file_get_contents(resource_path('views/components/site/icon.blade.php'));
        preg_match_all("#^\s+'([a-z0-9-]+)' => '#m", $source, $matches);
        $drawn = $matches[1];
        $this->assertSame($drawn, array_values(array_unique($drawn)), 'An icon is defined twice.');

        $pages = [...SiteIndustries::groups(), ...SiteIndustries::all()];
        foreach ($pages as $slug => $page) {
            $this->assertContains($page['icon'], $drawn, "$slug uses an icon that isn't drawn");
            foreach ([...$page['items'], ...($page['spotlights'] ?? [])] as $item) {
                if (count($item) === 3) {
                    $this->assertContains($item[0], $drawn, "$slug: {$item[1]}");
                }
            }
        }
        foreach (SiteFeatures::all() as $slug => $feature) {
            foreach ($feature['items'] as [$icon, $title]) {
                $this->assertContains($icon, $drawn, "feature $slug: $title");
            }
        }

        // Every group has its own icon, and no Education or Food page borrows another group's.
        $groupIcons = array_column(SiteIndustries::groups(), 'icon');
        $this->assertSame($groupIcons, array_values(array_unique($groupIcons)));
        $elsewhere = collect(SiteIndustries::all())->reject(fn (array $page) => in_array($page['group'], ['schools-academies', 'food-restaurants'], true))->pluck('icon')->all();
        foreach (['schools-academies', 'food-restaurants'] as $groupSlug) {
            foreach (SiteIndustries::pagesIn($groupSlug) as $slug => $page) {
                $this->assertNotContains($page['icon'], [...$elsewhere, ...$groupIcons], "$slug reuses another page's icon");
            }
        }
        $icons = collect([...SiteIndustries::pagesIn('schools-academies'), ...SiteIndustries::pagesIn('food-restaurants')])->pluck('icon')->all();
        $this->assertSame($icons, array_values(array_unique($icons)));
    }

    public function test_the_old_mobile_shop_feature_url_moves_permanently_under_shops(): void
    {
        $this->assertNull(SiteFeatures::find('mobile-shop-services'));
        $this->get('/features/mobile-shop-services')->assertStatus(301)->assertRedirect('/industries/mobile-shop');

        $this->get('/industries/mobile-shop')->assertOk()
            ->assertSee('Every income stream, not just product sales')
            ->assertSee('href="'.route('site.industry', 'retail-shops').'"', false);

        // /features#services still lands on the trade tools, which lead to every group.
        $features = $this->get('/features')->assertOk();
        foreach (SiteIndustries::groupSlugs() as $groupSlug) {
            $features->assertSee('href="'.route('site.industry', $groupSlug).'"', false);
        }
    }

    public function test_industries_menu_is_separate_from_features_and_lists_every_group_and_business_type(): void
    {
        $menu = SiteIndustries::menu();
        $this->assertSame(SiteIndustries::groupSlugs(), array_column($menu, 'slug'));
        $urls = [];
        foreach ($menu as $group) {
            $urls[] = $group['url'];
            $this->assertSame(array_keys(SiteIndustries::pagesIn($group['slug'])), array_column($group['items'], 'slug'));
            foreach ($group['items'] as $item) {
                $urls[] = $item['url'];
            }
        }
        $this->assertCount(39, $urls, 'Ten groups and 29 business types.');

        foreach (['/', '/pricing', '/industries', '/industries/pharmacy', '/industries/online-sellers', '/features/udhaar'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('id="site-industries-menu"', $html, $path);
            $this->assertStringContainsString('id="site-mobile-industries"', $html, $path);
            $this->assertStringContainsString('aria-label="Show all industries"', $html, $path);

            // The desktop Features dropdown holds capability pages only.
            $features = str($html)->after('id="site-features-menu"')->before('id="site-industries-menu"')->toString();
            $this->assertStringNotContainsString(url('/industries').'/', $features, "$path: an industry page in the Features menu");

            $desktop = str($html)->after('id="site-industries-menu"')->before('id="site-mobile-menu"')->toString();
            $mobile = str($html)->after('id="site-mobile-industries"')->before('</header>')->toString();
            foreach ($urls as $url) {
                $this->assertStringContainsString('href="'.$url.'"', $desktop, "$path desktop → $url");
                $this->assertStringContainsString('href="'.$url.'"', $mobile, "$path mobile → $url");
            }
        }

        $activePill = '#<div class="flex items-center rounded-full transition-colors bg-brand-50 text-brand-700">\s*<a href="'.preg_quote(route('site.industries'), '#').'"#';
        foreach (['/industries/kiryana-store', '/industries/salon-gym-fitness'] as $path) {
            $this->assertMatchesRegularExpression($activePill, $this->get($path)->getContent(), $path);
        }
        $this->assertDoesNotMatchRegularExpression($activePill, $this->get('/features/pos')->getContent());

        $this->assertMatchesRegularExpression(
            '#href="'.preg_quote(route('site.industry', 'salon'), '#').'" class="[^"]*bg-brand-50[^"]*"\s+aria-current="page"#',
            $this->get('/industries/salon')->getContent(),
        );
    }

    public function test_the_industries_overview_shows_every_group_with_its_business_types_and_no_unbuilt_group(): void
    {
        $response = $this->get('/industries')->assertOk();

        foreach (SiteIndustries::menu() as $group) {
            $response->assertSee('id="'.$group['slug'].'"', false)->assertSee('href="'.$group['url'].'"', false)->assertSee($group['summary']);
            foreach ($group['items'] as $industry) {
                $response->assertSee('href="'.$industry['url'].'"', false)->assertSee($industry['summary']);
            }
        }

        $text = strtolower(strip_tags($response->getContent()));
        // Food is built, catering included (P2); marriage halls are not part of it.
        foreach (['marriage hall'] as $unbuilt) {
            $this->assertStringNotContainsString($unbuilt, $text);
        }
    }

    public function test_home_footer_and_who_its_for_follow_the_industry_list(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $whoItsFor = str($html)->after('Made for the way you do business')->before('See every industry')->toString();
        foreach (SiteIndustries::menu() as $group) {
            $this->assertStringContainsString('href="'.$group['url'].'"', $whoItsFor, $group['slug']);
            foreach ($group['items'] as $industry) {
                $this->assertStringContainsString('href="'.$industry['url'].'"', $whoItsFor, $industry['slug']);
                $this->assertStringContainsString('>'.e($industry['short']).'</a>', $whoItsFor, $industry['slug']);
            }
        }

        $footer = str($html)->after('<footer')->before('</footer>')->toString();
        foreach (SiteIndustries::menu() as $group) {
            $this->assertStringContainsString('<a href="'.$group['url'].'" class="hover:text-brand-700">'.e($group['name']).'</a>', $footer);
        }
        $this->assertStringContainsString('<a href="'.route('site.industries').'" class="hover:text-brand-700">All industries</a>', $footer);
        $this->assertStringContainsString('salons, gyms and workshops', $footer);

        $this->assertStringContainsString('schools and academies, restaurants, bakeries and caterers, manufacturers, importers and agencies, and courier companies', $footer);

        $this->get('/')->assertSee('Does it work for salons, gyms and workshops?')->assertSee('Can a wholesaler or distributor use it?')
            ->assertSee('Can a school or academy use it?')->assertSee('Does it work for restaurants and bakeries?')
            ->assertSee('Can a factory, importer or agency use it?')
            ->assertSee('Can a courier company use it?')->assertSee('Ten kinds of business.')->assertDontSee('Nine kinds of business.');
        $this->get('/about')->assertSee('workshops, salons, spas, gyms and trainers')->assertSee('restaurants, home kitchens, bakeries and caterers')->assertSee('milestone and retainer billing for agencies');

        // Ten groups sit three across, the tenth centred on its own row: the mega-menu, the home cards and the features
        // trade cards. Pricing has no group cards any more: one page with a picker.
        $this->assertStringContainsString('grid min-h-0 grid-cols-3 gap-2', $html);
        $this->assertStringContainsString('sm:grid-cols-2 lg:grid-cols-12', $whoItsFor);
        $this->assertSame([0, 10], [substr_count($whoItsFor, 'lg:col-span-3'), substr_count($whoItsFor, 'lg:col-span-4')]);
        $features = str($this->get('/features')->getContent())->after('id="services"')->before('id="control"')->toString();
        $this->assertStringContainsString('sm:grid-cols-2 lg:grid-cols-12', $features);
        $this->assertSame([0, 10], [substr_count($features, 'lg:col-span-3'), substr_count($features, 'lg:col-span-4')]);
        $this->assertStringContainsString('data-pricing-picker', $this->get('/pricing')->getContent());
    }

    public function test_pricing_names_counter_services_plainly_and_each_group_lists_only_its_own_rows(): void
    {
        // Every plan belongs to one group and lists every row of that group (owner, 2026-12-18): ticked when
        // included, crossed out when not. Another group's tools never appear in its panel.
        $plans = [];
        foreach (BusinessGroup::cases() as $group) {
            $plans[$group->value] = \App\Models\Plan::create([
                'business_group' => $group, 'name' => 'Plan '.$group->value, 'price' => 3000, 'billing_interval' => 'monthly',
                'features' => [], 'limits' => [], 'feature_flags' => ['services' => true], 'trial_days' => 0, 'is_active' => true,
            ]);
        }

        $html = $this->get('/pricing')->assertOk()->getContent();
        $panel = fn (BusinessGroup $group) => str($html)->after('data-pricing-panel="'.$group->slug().'"')->before('</section>')->toString();

        $this->assertStringContainsString('Counter services (mobile shops)', $panel(BusinessGroup::Retail));
        $this->assertStringNotContainsString('Services module', $html);
        $this->assertStringNotContainsString('Counter services (mobile shops)', $panel(BusinessGroup::Food));

        foreach (BusinessGroup::cases() as $group) {
            $own = $panel($group);
            foreach (\App\Support\PlanCatalogue::rowsFor($group) as $row) {
                if ($row->feature() === null) {
                    $this->assertStringContainsString(e($row->displayLabel()), $own, $group->value.': '.$row->key);
                }
            }
        }

        // Rows only some sub-types use say who they are for.
        $this->assertStringContainsString('Purchase suggestions (for bakeries and caterers)', $panel(BusinessGroup::Food));
        $this->assertStringContainsString('Job cards', $panel(BusinessGroup::RepairCentres));
        $this->assertStringNotContainsString('Job cards', $panel(BusinessGroup::SalonFitness));
        $this->assertStringNotContainsString('Appointments', $panel(BusinessGroup::RepairCentres));

        // The rename is site copy only: the plan data keeps its own label.
        $this->assertSame('Services module', \App\Enums\FeatureKey::Services->label());
    }

    public function test_stale_copy_is_gone_and_new_capabilities_are_described(): void
    {
        // CRM and ERP are built for the sub-types that have them: nothing is left on the roadmap.
        $this->assertSame([], SiteFeatures::ROADMAP);
        foreach (['/', '/pricing', '/features'] as $path) {
            $this->get($path)->assertDontSee('HR management');
        }

        $this->get('/features/purchase-orders')->assertSee('Wholesalers, traders, distributors and multi-location shops');
        $this->get('/features/online-store')->assertSee('Shopify & WooCommerce')->assertSee('connect a Shopify or WooCommerce store from Settings');
        $this->get('/features/courier-booking')->assertSee('COD payouts')->assertSee('Returned parcels (RTO)')->assertSee('Any courier, typed in');

        $this->assertSame('Business Management Software', config('branding.tagline'));
    }

    public function test_no_page_advertises_marriage_halls_or_the_old_clothing_name_and_reminders_no_longer_deny_links(): void
    {
        // Bakeries and catering are built now (Food group); marriage halls are not.
        foreach (['/', '/features', '/industries', '/pricing', '/about'] as $path) {
            $text = strtolower(strip_tags($this->get($path)->getContent()));
            $this->assertStringNotContainsString('marriage hall', $text, $path);
            $this->assertStringNotContainsString('clothing & garments', html_entity_decode($text), $path);
        }

        $this->get('/features/udhaar')->assertDontSee('no payment links')->assertSee('links to the customer’s own account page');
    }

    public function test_pricing_lists_enquiries_and_purchase_suggestions_only_for_the_groups_that_sell_them(): void
    {
        // Plan rows since 2026-12-18 (owner): ticked or crossed out per plan, never an add-on.
        foreach (BusinessGroup::cases() as $group) {
            \App\Models\Plan::create([
                'business_group' => $group, 'name' => 'Plan '.$group->value, 'price' => 3000, 'billing_interval' => 'monthly',
                'features' => [], 'limits' => [], 'feature_flags' => ['tool:enquiries' => false], 'trial_days' => 0, 'is_active' => true,
            ]);
        }

        $html = $this->get('/pricing')->assertOk()->getContent();
        $panel = fn (string $slug) => str($html)->after('data-pricing-panel="'.$slug.'"')->before('</section>')->toString();

        $this->assertStringContainsString('Purchase suggestions', $panel('wholesale'));
        $this->assertStringContainsString('Not included: </span>Enquiries &amp; follow-ups (for distributors)', $panel('wholesale'));
        $this->assertStringContainsString('Not included: </span>Enquiries &amp; follow-ups', $panel('education'));
        $this->assertStringContainsString('Purchase suggestions (for manufacturers)', $panel('company'));

        foreach (['retail', 'online', 'repair'] as $slug) {
            $this->assertStringNotContainsString('Purchase suggestions', $panel($slug), $slug);
            $this->assertStringNotContainsString('Enquiries', $panel($slug), $slug);
        }
        $this->assertDoesNotMatchRegularExpression('/(enquir|purchase suggestion)[^<]{0,80}add-on/i', $html);
    }

    public function test_crm_and_erp_are_off_the_roadmap_and_the_empty_box_is_gone(): void
    {
        foreach (['/', '/features', '/pricing'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/(CRM|ERP)\s*<span[^>]*>Coming soon/', $html, $path);
            $this->assertStringNotContainsString('Customer relationship management', $html, $path);
            $this->assertStringNotContainsString('On the roadmap', $html, $path);
        }

        // Manufacturing ERP is described where it's built.
        $this->get('/industries/manufacturers')->assertSee('Bill of materials')->assertSee('Capacity load')->assertSee('By-products');
    }

    public function test_the_latest_tools_are_described_on_their_own_pages(): void
    {
        $pages = [
            'retail-shops' => ['Cashier shifts', 'Loyalty points'],
            'mobile-shop' => ['PTA status'],
            'kiryana-store' => ['Weighing-scale labels'],
            'clothing-shoes' => ['Alterations', 'Layaway'],
            'wholesaler' => ['Bilty &amp; transporter'],
            'trader' => ['Bilty &amp; transporter'],
            'importers-trading' => ['Bilty &amp; transporter'],
            'online-sellers' => ['Order confirmation', 'Leopards, PostEx, TCS, Trax or M&amp;P'],
            'salon' => ['Online booking &amp; waitlist', 'Automatic renewals', 'come off stock by themselves'],
            'spa' => ['Products used', 'Automatic renewals'],
            'gym' => ['Progress &amp; workout plans', 'Automatic renewals'],
            'personal-training' => ['Progress &amp; workout plans', 'Online booking &amp; waitlist'],
            'repair-workshop' => ['Maintenance contracts (AMC)', 'Photos &amp; checklist', 'Unit history'],
            'schools-academies' => ['Homework diary', 'Library', 'Bank challan', 'online admission form'],
            'college' => ['Semesters, GPA &amp; transcripts', 'per semester by credit hour'],
            'restaurants' => ['Floor plan', 'Equally, by item'],
            'home-kitchens' => ['Tiffin plans'],
            'bakeries-sweets' => ['Standing orders'],
            'catering-events' => ['Crew &amp; event sheet'],
            'companies-agencies' => ['in rupees or a foreign currency'],
            'agencies' => ['Staff utilisation'],
            'courier-logistics' => ['or by SMS'],
            'local-courier' => ['Reverse pickups', 'Risky receivers'],
            'hospital' => ['Ward charts', 'Emergency &amp; MLC', 'Births &amp; deaths', 'Blood bank', 'Sterile supply (CSSD)'],
        ];
        foreach ($pages as $slug => $texts) {
            $html = $this->get('/industries/'.$slug)->assertOk()->getContent();
            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $html, "/industries/$slug lacks “{$text}”");
            }
        }
        $this->get('/industries/hospital')->assertDontSee('Nursing notes and medicine charts on the ward aren’t part of it yet');

        $this->get('/features/payroll')->assertSee('Staff leave')->assertSee('Income tax &amp; EOBI', false)->assertSee('Check the slabs with your accountant');
        $this->get('/features/pos')->assertSee('sales tax register');
        $this->get('/features/courier-booking')->assertSee('Leopards, PostEx, TCS, Trax or M&amp;P', false)
            ->assertSee('M&amp;P labels print from your M&amp;P portal', false)->assertDontSee('on the roadmap');
    }

    public function test_the_pricing_faq_says_which_plans_include_purchase_orders_and_payroll_from_plan_data(): void
    {
        // Retail's own plans: a plan with no group is shown nowhere (2026-12-18).
        $plans = collect(['Starter', 'Growth', 'Commerce'])->map(fn (string $name) => $this->groupPlan($name))->sortBy('sort_order')->values();
        $this->assertGreaterThanOrEqual(2, $plans->count());

        foreach ($plans as $i => $plan) {
            $plan->update(['feature_flags' => ['purchase_orders' => true, 'payroll' => $i > 0] + ($plan->feature_flags ?? [])]);
        }
        $withPayroll = $plans->slice(1)->pluck('name')->join(', ', ' and ');

        $this->get('/pricing/retail')->assertOk()
            ->assertSee('Purchase orders are included in every plan.')
            ->assertSee('Payroll is included in '.$withPayroll.'.')
            ->assertSee('On a plan without one, add it as a monthly add-on')
            ->assertDontSee('Some plans include them');

        foreach ($plans as $plan) {
            $plan->update(['feature_flags' => ['purchase_orders' => true, 'payroll' => true] + ($plan->feature_flags ?? [])]);
        }

        $this->get('/pricing/retail')
            ->assertSee('Purchase orders are included in every plan. Payroll is included in every plan.')
            ->assertDontSee('On a plan without one');
    }

    public function test_every_feature_line_comes_from_the_original_site_copy(): void
    {
        // The original single Features page and the home page, as they were before the split.
        $original = file_get_contents(base_path('tests/Fixtures/site-copy-before-feature-split.txt'));

        foreach (array_diff_key(SiteFeatures::all(), array_flip(SiteFeatures::NEW_COPY)) as $slug => $feature) {
            foreach (array_merge([$feature['summary'], $feature['title'], $feature['lead'], $feature['eyebrow']], array_column($feature['items'], 1), array_column($feature['items'], 2), array_column($feature['spotlights'] ?? [], 0), array_column($feature['spotlights'] ?? [], 1)) as $line) {
                $this->assertStringContainsString($line, $original, "$slug: “{$line}” is not in the original copy");
            }
        }
    }
}
