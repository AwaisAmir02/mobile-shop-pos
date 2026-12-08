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
        $this->assertSame(['retail-shops', 'wholesale-distribution', 'online-sellers', 'service-businesses', 'schools-academies', 'food-restaurants', 'companies-agencies'], SiteIndustries::groupSlugs());
        $this->assertSame(
            ['mobile-shop', 'pharmacy', 'kiryana-store', 'clothing-shoes', 'wholesaler', 'trader', 'distributor', 'social-seller', 'daraz-seller', 'online-brand', 'repair-workshop', 'salon', 'spa', 'gym', 'personal-training', 'school', 'college', 'academy', 'restaurants', 'home-kitchens', 'bakeries-sweets', 'catering-events', 'manufacturers', 'importers-trading', 'agencies'],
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
        $this->get('/industries/service-businesses')->assertSee('Runs together with Spas')->assertSee('Runs together with Gyms');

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

        foreach (['bakery', 'wholesale', 'clinic', 'mobile-shop-services', 'nope'] as $unknown) {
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
        // Only Company is not yet live (owner, 2026-12-07); its pages all say New.
        $group = SiteIndustries::findGroup('companies-agencies');
        $this->assertSame('New', $group['badge']);
        $this->get('/industries/companies-agencies')->assertSee('role="note"', false)->assertSee($group['notice']);
        foreach (SiteIndustries::pagesIn('companies-agencies') as $slug => $page) {
            $this->assertSame('New', $page['badge'], $slug);
            $this->get('/industries/'.$slug)->assertSee('role="note"', false)->assertSee($page['notice']);
        }

        // Online, Services, Schools and Food are live (owner, 2026-12-07): no New badge and no
        // "rolling out" wording, but each keeps a plain note for the parts still untried on real accounts or hardware.
        foreach (['online-sellers', 'service-businesses', 'schools-academies', 'food-restaurants'] as $groupSlug) {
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
            $this->assertSame($column['slug'] === 'companies-agencies' ? 'New' : null, $column['badge'], $column['slug']);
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

        // The distributor page states the gap plainly instead.
        $this->get('/industries/distributor')->assertSee('There’s no order-booker mobile app or van stock count yet');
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
            // Tax: own rates only; no PRA / SRB / KPRA / FBR link, e-invoicing or fiscal receipts.
            'compliant', 'compliance', 'certified', 'certification', 'approved by', 'fiscal', 'e-invoicing', 'e-invoice',
            'fbr integrat', 'pra integrat', 'srb integrat', 'kpra integrat', 'fbr-integrated', 'pra-integrated', 'tax-ready', 'pos id',
            // Food safety: allergen notes are the shop's own words.
            'food safety', 'food-safety', 'pfa', 'halal certif', 'allergen-free', 'allergen checked',
            // Delivery apps: the connection exists, no app has connected yet.
            'foodpanda integration', 'connected to foodpanda', 'foodpanda partner', 'official foodpanda', 'live on foodpanda', 'syncs with foodpanda', 'cheetay integration', 'bykea integration',
            // Not built yet.
            'equal split', 'split equally', 'pay online on the order page', 'offline mode', '1bill', 'menu sync', 'self-booking',
            'import students', 'student import',
            // No Terms of Service or Privacy Policy page exists anywhere yet.
            'privacy policy', 'terms of service', 'terms and conditions', 'terms & conditions', 'terms of use', 'gdpr', 'dpa ',
        ];

        foreach ($paths as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $text = strtolower(html_entity_decode(strip_tags($html)));
            foreach ($claims as $claim) {
                $this->assertStringNotContainsString($claim, $text, "$path claims “{$claim}”");
            }
            $this->assertStringNotContainsString('/privacy', $html, "$path links a privacy page that doesn't exist");
            $this->assertStringNotContainsString('/terms', $html, "$path links a terms page that doesn't exist");
        }

        // Where a gap matters, the page says so plainly instead.
        $this->get('/industries/food-restaurants')
            ->assertSee('doesn’t connect to or file anything with a tax department')
            ->assertSee('Delivery apps such as foodpanda aren’t connected to us yet');
        $this->get('/')->assertSee('HisabOKitab doesn’t file anything with a tax department');
        $this->get('/industries/home-kitchens')->assertSee('Customers pay cash on delivery or at pickup for now');
        // Companies: tax at the shop's own rates. P2 is built (2026-12-07): what's still by hand is named,
        // the plan gates are said, and importers aren't promised the Wholesale group's trade prices.
        $this->get('/industries/companies-agencies')->assertSee('doesn’t connect to or file anything with FBR or a provincial tax department')
            ->assertSee('come with plans that include purchase orders')->assertSee('come with plans that include payroll');
        $this->get('/industries/importers-trading')
            ->assertSee('Import shipments')->assertSee('Landed cost')->assertSee('Foreign-currency purchases')
            ->assertSee('they’re never fetched automatically')->assertSee('Returning imported stock to a supplier is in rupees')
            ->assertDontSee('Wholesale rates')->assertDontSee('aren’t built yet');
        $this->get('/industries/agencies')->assertSee('Timesheets')->assertSee('Project profit')
            ->assertSee('billing by the hour isn’t built')->assertDontSee('come next');
        $this->get('/industries/manufacturers')->assertSee('Work orders')->assertSee('Job work')->assertSee('Rejects with reasons');

        // Sales tax for every business but food and schools, at its own rates.
        $this->get('/industries/wholesale-distribution')->assertSee('Sales tax on the invoice');
        $this->get('/features/pos')->assertSee('Sales tax at your rates')->assertSee('Nothing is sent to or filed with a tax department');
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
            'manufacturers' => ['Enquiries', 'Purchase suggestions'],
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
        $this->assertCount(32, $urls);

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
        foreach (['/industries/kiryana-store', '/industries/service-businesses'] as $path) {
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

        $this->assertStringContainsString('schools and academies, restaurants, bakeries and caterers, and manufacturers, importers and agencies', $footer);

        $this->get('/')->assertSee('Does it work for salons, gyms and workshops?')->assertSee('Can a wholesaler or distributor use it?')
            ->assertSee('Can a school or academy use it?')->assertSee('Does it work for restaurants and bakeries?')
            ->assertSee('Can a factory, importer or agency use it?')
            ->assertSee('Seven kinds of business.')->assertDontSee('Six kinds of business.');
        $this->get('/about')->assertSee('workshops, salons, spas, gyms and trainers')->assertSee('restaurants, home kitchens, bakeries and caterers')->assertSee('milestone and retainer billing for agencies');

        // Seven groups sit four across, then three: the mega-menu, the home cards, the features trade cards and pricing.
        $this->assertStringContainsString('grid min-h-0 grid-cols-4 gap-2', $html);
        $this->assertStringContainsString('sm:grid-cols-2 lg:grid-cols-12', $whoItsFor);
        $this->assertSame(4, substr_count($whoItsFor, 'lg:col-span-3'));
        $this->assertSame(3, substr_count($whoItsFor, 'lg:col-span-4'));
        $features = str($this->get('/features')->getContent())->after('id="services"')->before('id="control"')->toString();
        $this->assertStringContainsString('sm:grid-cols-2 lg:grid-cols-12', $features);
        $this->assertSame([4, 3], [substr_count($features, 'lg:col-span-3'), substr_count($features, 'lg:col-span-4')]);
        $pricing = $this->get('/pricing')->getContent();
        $this->assertSame([4, 3], [substr_count($pricing, 'data-pricing-card="') > 0 ? substr_count($pricing, 'lg:col-span-3') : 0, substr_count($pricing, 'lg:col-span-4')]);
    }

    public function test_pricing_names_counter_services_plainly_and_lists_every_groups_tools(): void
    {
        foreach (\App\Models\Plan::active()->get() as $plan) {
            $plan->update(['feature_flags' => ['services' => true] + ($plan->feature_flags ?? [])]);
        }

        // Pricing is per kind of business since the pricing redesign (S3, 2026-12-02): each
        // group's page lists its own tools, and the counter services line only where it applies.
        $this->get('/pricing/retail')->assertOk()
            ->assertSee('Counter services (mobile shops)')
            ->assertDontSee('Services module');
        $this->get('/pricing/food')->assertOk()->assertDontSee('Counter services (mobile shops)')->assertDontSee('Services module');

        $lines = [
            'wholesale' => ['Trade prices, credit limits &amp; dues aging for wholesalers', 'Sales orders, load sheets, routes &amp; trade schemes for distributors'],
            'online' => ['Delivery charges, courier payouts &amp; RTO returns for online sellers'],
            'services' => ['Appointments, staff commission &amp; memberships for salons, spas &amp; gyms', 'Job cards with estimates for repair workshops'],
            'education' => ['Fee vouchers, defaulters &amp; attendance for schools &amp; academies', 'Batches &amp; teacher fee share for academies'],
            'food' => ['Tables, kitchen tickets, recipes &amp; your own tax rates for restaurants', 'Production &amp; cake orders for bakeries, per-head quotes for caterers'],
        ];

        foreach ($lines as $group => $expected) {
            $page = $this->get('/pricing/'.$group)->assertOk();
            foreach ($expected as $line) {
                $page->assertSee($line, false);
            }
            foreach (array_diff_key($lines, [$group => true]) as $others) {
                $page->assertDontSee($others[0], false);
            }
        }

        $this->get('/pricing/services')->assertSee('the tools for your kind of business: appointments, staff commission &amp; memberships for salons', false);
        $this->get('/pricing')->assertDontSee('Is there a separate plan for wholesalers, online sellers, salons, schools or restaurants?');

        // The rename is site copy only: the plan data keeps its own label.
        $this->assertSame('Services module', \App\Enums\FeatureKey::Services->label());
    }

    public function test_stale_copy_is_gone_and_new_capabilities_are_described(): void
    {
        // CRM left the roadmap on 2026-12-08: Enquiries is built (industry and pricing pages).
        $this->assertSame(['ERP'], array_column(SiteFeatures::ROADMAP, 0));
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

    public function test_pricing_lists_enquiries_and_purchase_suggestions_only_for_the_types_that_have_them(): void
    {
        // Both come with the business type (BusinessCategory::sharedTools()), not the plan:
        // listed with the group's tools, never as an add-on or a plan feature.
        $lines = [
            'wholesale' => ['Purchase suggestions from low stock and booked orders for wholesalers, traders &amp; distributors', 'Enquiries from new shops, added to a route when they say yes, for distributors'],
            'education' => ['Admission enquiries with follow-ups for schools, colleges &amp; academies'],
            'food' => ['Purchase suggestions from low stock and confirmed catering events for bakeries &amp; caterers'],
            'company' => ['Enquiries with follow-ups that become quotations, for every company', 'Purchase suggestions from low stock and open work orders for manufacturers'],
        ];

        foreach ($lines as $group => $expected) {
            $html = $this->get('/pricing/'.$group)->assertOk()->getContent();
            foreach ($expected as $line) {
                // Once in "Included in every plan", and in the FAQ's list of this type's tools (never first, so after "; ").
                $this->assertSame(1, substr_count($html, '<span>'.$line.'</span>'), $group.': '.$line);
                $this->assertStringContainsString('; '.$line, $html, $group.' FAQ: '.$line);
            }
            $this->assertDoesNotMatchRegularExpression('/(enquir|purchase suggestion)[^<]{0,80}add-on/i', $html, $group);
        }

        foreach (['retail', 'online', 'services'] as $group) {
            $this->get('/pricing/'.$group)->assertOk()->assertDontSee('Purchase suggestions')->assertDontSee('purchase suggestions')->assertDontSee('nquiries with follow-ups');
        }

        $this->get('/pricing')->assertOk()
            ->assertSee('That includes enquiries with follow-ups for companies, distributors, schools, colleges and academies, and purchase suggestions for wholesalers, traders, distributors, manufacturers, bakeries and caterers', false)
            ->assertSee('turning a suggestion into a purchase order needs a plan with purchase orders', false);
    }

    public function test_crm_is_no_longer_on_the_roadmap_and_one_planned_module_takes_the_full_width(): void
    {
        foreach (['/', '/features', '/pricing'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertDoesNotMatchRegularExpression('/CRM\s*<span[^>]*>Coming soon/', $html, $path);
            $this->assertStringNotContainsString('Customer relationship management', $html, $path);
            $this->assertMatchesRegularExpression('/ERP\s*<span[^>]*>Coming soon/', $html, $path);
            // One planned module: a single column, not one card in a three-column grid.
            $this->assertMatchesRegularExpression('/<ul class="mt-5 grid grid-cols-1 gap-4">\s*<li[^>]*>\s*<p[^>]*>ERP/', $html, $path);
        }
    }

    public function test_the_pricing_faq_says_which_plans_include_purchase_orders_and_payroll_from_plan_data(): void
    {
        $plans = \App\Models\Plan::active()->ordered()->get();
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
