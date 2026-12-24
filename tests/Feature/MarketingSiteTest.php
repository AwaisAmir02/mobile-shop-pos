<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MarketingSiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Livewire::flushState();
    }

    public static function pages(): array
    {
        return [
            'home' => ['/', 'POS & Business Management Software in Pakistan | HisabOKitab'],
            'features' => ['/features', 'Features: POS, Inventory, Udhaar, Payroll & WhatsApp | HisabOKitab'],
            'industries' => ['/industries', 'Business Software for Every Industry in Pakistan | HisabOKitab'],
            'pricing' => ['/pricing', 'POS Software Pricing in Pakistan: Plans in PKR | HisabOKitab'],
            'about' => ['/about', 'About Us: Business Software Made in Pakistan | HisabOKitab'],
            'contact' => ['/contact', 'Contact Us: WhatsApp, Email & Phone | HisabOKitab'],
            'feature: pos' => ['/features/pos', 'POS Billing Software in Pakistan: Sales & Invoices | HisabOKitab'],
            'feature: returns-exchange' => ['/features/returns-exchange', 'Sales Returns, Exchange & Store Credit for Shops | HisabOKitab'],
            'feature: stock' => ['/features/stock', 'Inventory & Stock Management Software in Pakistan | HisabOKitab'],
            'feature: purchase-orders' => ['/features/purchase-orders', 'Purchase Order & Goods Receipt Software | HisabOKitab'],
            'feature: udhaar' => ['/features/udhaar', 'Udhaar App & Digital Khata for Shops in Pakistan | HisabOKitab'],
            'feature: cash-balances' => ['/features/cash-balances', 'Cash in Hand, JazzCash, Easypaisa & Bank Balances | HisabOKitab'],
            'feature: reports' => ['/features/reports', 'Business Reports, Profit & Expense Tracking | HisabOKitab'],
            'feature: double-entry-ledger' => ['/features/double-entry-ledger', 'Double-Entry Accounting Ledger for Small Businesses | HisabOKitab'],
            'feature: online-store' => ['/features/online-store', 'Connect Your Online Store: Live Stock & Orders API | HisabOKitab'],
            'feature: courier-booking' => ['/features/courier-booking', 'Courier Booking: Leopards, PostEx, TCS, Trax & M&P | HisabOKitab'],
            'feature: payroll' => ['/features/payroll', 'Payroll & Salary Software for Small Businesses | HisabOKitab'],
            'feature: multi-branch' => ['/features/multi-branch', 'Multi-Branch Business Software | HisabOKitab'],
            'feature: whatsapp-ordering' => ['/features/whatsapp-ordering', 'WhatsApp Ordering Chatbot for Your Business | HisabOKitab'],
            'feature: social-posting' => ['/features/social-posting', 'Facebook & Instagram Posting from Your Product List | HisabOKitab'],
            'feature: meta-ads' => ['/features/meta-ads', 'Run Facebook, Instagram & WhatsApp Ads | HisabOKitab'],
            'industry: pharmacy' => ['/industries/pharmacy', 'Pharmacy Software in Pakistan: Medical Store POS | HisabOKitab'],
            'industry: kiryana-store' => ['/industries/kiryana-store', 'Kiryana Store Software: Grocery POS & Udhaar App | HisabOKitab'],
            'industry: clothing-shoes' => ['/industries/clothing-shoes', 'Clothing & Shoe Shop POS Software in Pakistan | HisabOKitab'],
            'industry: retail-shops' => ['/industries/retail-shops', 'Retail POS Software for Shops in Pakistan | HisabOKitab'],
            'industry: wholesale-distribution' => ['/industries/wholesale-distribution', 'Distribution & Wholesale Software in Pakistan | HisabOKitab'],
            'industry: online-sellers' => ['/industries/online-sellers', 'Software for Online Sellers in Pakistan: COD & Stock | HisabOKitab'],
            'industry: salon-gym-fitness' => ['/industries/salon-gym-fitness', 'Salon, Spa & Gym Software in Pakistan | HisabOKitab'],
            'industry: repair-service-centres' => ['/industries/repair-service-centres', 'Workshop & Job Card Software in Pakistan | HisabOKitab'],
            'industry: mobile-shop' => ['/industries/mobile-shop', 'Mobile Shop Software Pakistan: IMEI, Repairs & Loads | HisabOKitab'],
            'industry: wholesaler' => ['/industries/wholesaler', 'Wholesale Billing Software Pakistan: Credit & Aging | HisabOKitab'],
            'industry: trader' => ['/industries/trader', 'Trading Business Software: Rates, Credit & Contra | HisabOKitab'],
            'industry: distributor' => ['/industries/distributor', 'FMCG Distribution Software Pakistan: Routes & Schemes | HisabOKitab'],
            'industry: social-seller' => ['/industries/social-seller', 'Instagram & Facebook Seller Software: COD & Couriers | HisabOKitab'],
            'industry: daraz-seller' => ['/industries/daraz-seller', 'Daraz Seller Inventory Software & Payout Reconciliation | HisabOKitab'],
            'industry: online-brand' => ['/industries/online-brand', 'Shopify Inventory Software Pakistan for Online Brands | HisabOKitab'],
            'industry: repair-workshop' => ['/industries/repair-workshop', 'Workshop Management & Job Card Software Pakistan | HisabOKitab'],
            'industry: salon' => ['/industries/salon', 'Salon Software Pakistan: Salon POS & Appointments | HisabOKitab'],
            'industry: spa' => ['/industries/spa', 'Spa & Beauty Clinic Software: Bookings & Packages | HisabOKitab'],
            'industry: gym' => ['/industries/gym', 'Gym Management Software Pakistan: Fees & Biometric | HisabOKitab'],
            'industry: personal-training' => ['/industries/personal-training', 'Personal Trainer & Fitness Studio Software | HisabOKitab'],
            'industry: schools-academies' => ['/industries/schools-academies', 'Education Software for Schools, Colleges & Academies | HisabOKitab'],
            'industry: school' => ['/industries/school', 'School Management Software Pakistan: Fees & Results | HisabOKitab'],
            'industry: college' => ['/industries/college', 'College Management Software Pakistan: Fees & Attendance | HisabOKitab'],
            'industry: academy' => ['/industries/academy', 'Academy Management Software Pakistan: Batches & Fees | HisabOKitab'],
            'industry: food-restaurants' => ['/industries/food-restaurants', 'Restaurant & Food Business Software in Pakistan | HisabOKitab'],
            'industry: restaurants' => ['/industries/restaurants', 'Restaurant POS Pakistan: Tables, KOT, QR & Split Bills | HisabOKitab'],
            'industry: home-kitchens' => ['/industries/home-kitchens', 'Home Kitchen & Cloud Kitchen Software Pakistan | HisabOKitab'],
            'industry: bakeries-sweets' => ['/industries/bakeries-sweets', 'Bakery POS Software Pakistan: Production & Cake Orders | HisabOKitab'],
            'industry: catering-events' => ['/industries/catering-events', 'Catering Management Software Pakistan: Quotes & Events | HisabOKitab'],
        ];
    }

    /**
     * @dataProvider pages
     */
    public function test_every_public_page_renders_with_its_own_title_description_and_one_h1(string $path, string $title): void
    {
        $response = $this->get($path)->assertOk();
        $html = $response->getContent();

        $this->assertStringContainsString('<title>'.e($title).'</title>', $html);
        $this->assertMatchesRegularExpression('/<meta name="description" content="[^"]{50,}">/', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url($path === '/' ? '' : $path).'">', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringNotContainsString('livewire', strtolower($html));
        $response->assertSee('Log in')->assertSee('Get started');
    }

    public function test_the_google_tag_is_on_every_public_page_and_nowhere_in_the_app(): void
    {
        $head = "'https://www.googletagmanager.com/gtm.js?id='+i+dl;";
        $container = "(window,document,'script','dataLayer','GTM-T9NJ569Q');</script>";
        $noscript = '<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-T9NJ569Q"';

        foreach ([...array_column(self::pages(), 0), '/signup'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            [$inHead, $inBody] = explode('</head>', $html, 2);

            // Standard GTM snippet in <head>, the noscript iframe first thing in <body>.
            $this->assertSame(1, substr_count($inHead, $head), $path);
            $this->assertSame(1, substr_count($inHead, $container), $path);
            $this->assertSame(1, substr_count($html, $noscript), $path);
            $this->assertMatchesRegularExpression('/<body[^>]*>\s*<!-- Google Tag Manager \(noscript\) -->\s*'.preg_quote($noscript, '/').'/', $inBody, $path);

            // GA4 lives inside the container, never as a direct gtag config call.
            $this->assertStringNotContainsString('gtag(', $html, $path);
            $this->assertStringNotContainsString('G-CSF00KWLHT', $html, $path);
        }

        $this->get('/login')->assertOk()->assertDontSee('googletagmanager', false);

        $shop = Shop::create(['name' => 'Shop A']);
        $owner = User::factory()->create(['shop_id' => $shop->id]);
        $this->actingAs($owner)->get('/dashboard')->assertOk()->assertDontSee('googletagmanager', false);
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'shop_id' => null]))
            ->get(route('admin.dashboard'))->assertOk()->assertDontSee('googletagmanager', false);

        // Changeable from .env without a code edit, and off when blank or running locally.
        config(['services.google_tag.container_id' => 'GTM-OTHER']);
        $this->get('/pricing')->assertSee("'dataLayer','GTM-OTHER');", false)->assertSee('ns.html?id=GTM-OTHER', false);

        config(['services.google_tag.container_id' => '']);
        $this->get('/pricing')->assertOk()->assertDontSee('googletagmanager', false);

        config(['services.google_tag.container_id' => 'GTM-T9NJ569Q']);
        $this->app['env'] = 'local';
        $this->get('/pricing')->assertOk()->assertDontSee('googletagmanager', false);
    }

    public function test_a_logged_in_user_still_goes_straight_to_their_shop_from_the_root(): void
    {
        $shop = Shop::create(['name' => 'Shop A']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id]));

        $this->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_a_super_admin_still_goes_to_the_admin_dashboard_from_the_root(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'shop_id' => null]));

        $this->get('/')->assertRedirect(route('admin.dashboard'));
    }

    public function test_logged_in_users_can_browse_the_site_and_are_offered_their_dashboard(): void
    {
        $shop = Shop::create(['name' => 'Shop A']);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id]));

        $this->get('/pricing')->assertOk()->assertSee('Open dashboard')->assertDontSee('href="'.route('login').'"', false);
    }

    public function test_login_is_unchanged_and_still_reachable(): void
    {
        $this->get('/login')->assertOk()->assertSee(config('branding.name'));
    }

    public function test_contact_details_come_from_config(): void
    {
        config(['site.contact.email' => 'team@example.pk', 'site.contact.whatsapp' => '923451234567', 'site.contact.phone' => '+92 345 1234567']);

        $this->get('/contact')
            ->assertOk()
            ->assertSee('mailto:team@example.pk', false)
            ->assertSee('https://wa.me/923451234567', false)
            ->assertSee('tel:+923451234567', false)
            ->assertSee('Karachi, Pakistan');
    }

    public function test_the_footer_links_to_each_page_and_lists_the_real_contact_details(): void
    {
        $footer = str($this->get('/')->assertOk()->getContent())->after('<footer')->before('</footer>')->toString();

        foreach (['site.features' => 'Features', 'site.pricing' => 'Pricing', 'site.about' => 'About', 'login' => 'Log in'] as $route => $label) {
            $this->assertStringContainsString('<a href="'.route($route).'" class="hover:text-brand-700">'.$label.'</a>', $footer);
        }

        $this->assertStringContainsString('<a href="https://wa.me/923033103363" class="hover:text-brand-700" rel="noopener">WhatsApp us</a>', $footer);
        $this->assertStringContainsString('<a href="https://wa.me/923033103363" class="hover:text-brand-700" rel="noopener">+92 303 3103363</a>', $footer);
        $this->assertStringContainsString('<a href="mailto:info@hisabokitab.com" class="hover:text-brand-700">info@hisabokitab.com</a>', $footer);
        $this->assertStringNotContainsString('placeholder@', $footer);
    }

    public function test_only_future_ad_channels_are_marked_coming_soon(): void
    {
        foreach (['/', '/features/meta-ads'] as $path) {
            $html = $this->get($path)->getContent();

            foreach (['Google Ads', 'YouTube Ads', 'LinkedIn Ads'] as $channel) {
                $this->assertMatchesRegularExpression('/'.$channel.'\s*<span[^>]*>Coming soon/', $html);
            }

            $this->assertDoesNotMatchRegularExpression('/(WhatsApp|Meta|Facebook|Instagram|Status)[^<]{0,40}<span[^>]*>Coming soon/', $html);
        }
    }

    public function test_planned_modules_are_only_ever_shown_as_coming_soon(): void
    {
        foreach (['/', '/pricing', '/features'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            // The roadmap box shows only while something is planned.
            if (\App\Support\SiteFeatures::ROADMAP === []) {
                $this->assertStringNotContainsString('Planned, not available yet', $html, $path);
            } else {
                $this->assertStringContainsString('Planned, not available yet', $html, $path);
            }
            foreach (array_column(\App\Support\SiteFeatures::ROADMAP, 0) as $module) {
                $this->assertMatchesRegularExpression('/'.preg_quote($module, '/').'\s*<span[^>]*>Coming soon/', $html, "$path: $module");
            }
        }

        $names = strtolower(implode(' ', array_column(\App\Support\SiteFeatures::all(), 'name')).' '.implode(' ', \App\Support\SiteFeatures::slugs()));
        foreach (['crm', 'erp', 'hr management'] as $module) {
            $this->assertStringNotContainsString($module, $names);
        }

        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $this->get('/')->getContent(), $json);
        $software = collect(json_decode($json[1], true)['@graph'])->firstWhere('@type', 'SoftwareApplication');
        $this->assertNotEmpty(array_intersect(['Double-Entry Ledger', 'Online Store Connection'], $software['featureList']));
        $this->assertEmpty(preg_grep('/CRM|ERP|HR/', $software['featureList']));
    }

    public function test_the_ledger_and_online_store_pages_say_plainly_they_are_not_on_for_everyone(): void
    {
        $this->get('/features/double-entry-ledger')->assertOk()
            ->assertSee('role="note"', false)
            ->assertSee('The ledger is off by default and isn’t switched on for any business automatically.')
            ->assertSee('On request');

        $this->get('/features/online-store')->assertOk()
            ->assertSee('role="note"', false)
            ->assertSee('no store is using it live yet')
            ->assertSee('needs your store’s developer');

        $features = $this->get('/features')->getContent();
        $this->assertMatchesRegularExpression('/Double-Entry Ledger<span[^>]*>On request/', $features);
        $this->assertMatchesRegularExpression('/Online Store Connection<span[^>]*>New/', $features);
    }

    public function test_no_page_claims_organic_whatsapp_status_posting(): void
    {
        foreach (array_column(self::pages(), 0) as $path) {
            $text = strtolower(strip_tags($this->get($path)->getContent()));

            $this->assertDoesNotMatchRegularExpression('/(post|posting|publish|update)s?\s+(to|on|in)\s+(your\s+)?whatsapp status/', $text, $path);
        }
    }

    public function test_every_page_has_a_unique_title_and_description_of_a_sensible_length(): void
    {
        $titles = [];
        $descriptions = [];

        foreach (array_column(self::pages(), 0) as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            preg_match('#<title>(.*?)</title>#', $html, $title);
            preg_match('#<meta name="description" content="([^"]*)">#', $html, $description);
            $title = html_entity_decode($title[1]);
            $description = html_entity_decode($description[1]);

            $this->assertLessThanOrEqual(70, mb_strlen($title), "$path title: $title");
            $this->assertGreaterThanOrEqual(110, mb_strlen($description), "$path description is thin");
            $this->assertLessThanOrEqual(200, mb_strlen($description), "$path description is too long");
            $titles[] = $title;
            $descriptions[] = $description;
        }

        $this->assertSame($titles, array_values(array_unique($titles)), 'Two pages share a title.');
        $this->assertSame($descriptions, array_values(array_unique($descriptions)), 'Two pages share a description.');
    }

    public function test_every_page_carries_structured_data_and_social_tags(): void
    {
        foreach (array_column(self::pages(), 0) as $path) {
            $html = $this->get($path)->getContent();
            $this->assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $json), $path);
            $data = json_decode($json[1], true, flags: JSON_THROW_ON_ERROR);
            $types = array_column($data['@graph'], '@type');
            $this->assertContains('Organization', $types, $path);
            $this->assertContains('WebSite', $types, $path);
            if ($path !== '/') {
                $this->assertContains('BreadcrumbList', $types, $path);
            }

            $this->assertStringContainsString('<meta property="og:image" content="'.\Illuminate\Support\Facades\Vite::asset('resources/images/site/og-image.png').'">', $html);
            $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
            $this->assertStringNotContainsString('name="robots"', $html, $path);
        }

        $this->assertSame([1200, 630], array_slice(getimagesize(resource_path('images/site/og-image.png')), 0, 2));
    }

    public function test_home_and_pricing_faq_markup_matches_the_visible_questions_and_images_have_alt_text(): void
    {
        foreach (['/', '/pricing'] as $path) {
            $html = $this->get($path)->getContent();
            preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $json);
            $faq = collect(json_decode($json[1], true)['@graph'])->firstWhere('@type', 'FAQPage');
            $this->assertNotNull($faq, $path);
            foreach ($faq['mainEntity'] as $question) {
                $this->assertStringContainsString(e($question['name']), $html, $path);
            }
        }

        foreach (array_column(self::pages(), 0) as $path) {
            preg_match_all('#<img\b[^>]*>#', $this->get($path)->getContent(), $images);
            foreach ($images[0] as $image) {
                // Empty alt is allowed: the only one is decoration inside a mockup that has its own aria-label.
                $this->assertMatchesRegularExpression('#\salt="#', $image, $path);
            }
        }
    }

    public function test_signup_completion_login_and_app_paths_stay_out_of_search(): void
    {
        $this->get('/login')->assertSee('<meta name="robots" content="noindex, follow">', false);
        $robots = $this->get('/robots.txt')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->getContent();
        $this->assertStringContainsString('Disallow: /admin', $robots);
        $this->assertStringContainsString('Sitemap: '.route('site.sitemap'), $robots);
    }

    public function test_every_image_the_site_uses_ships_inside_the_build(): void
    {
        // The live web root only gets public/build on deploy, so a site image anywhere else in public/ goes missing.
        foreach (['/', '/features', '/features/pos', '/pricing'] as $path) {
            preg_match_all('#(?:src|srcset|content)="([^"]+\.(?:png|webp|jpe?g|svg))#', $this->get($path)->getContent(), $urls);
            foreach (array_unique($urls[1]) as $url) {
                $this->assertStringContainsString('/build/assets/', $url, "$path uses $url");
            }
        }
        $this->assertDirectoryDoesNotExist(public_path('branding/site'));
        $this->assertFileDoesNotExist(public_path('robots.txt'));
    }

    public function test_sitemap_lists_every_public_page(): void
    {
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml');

        foreach (['home', 'site.features', 'site.industries', 'site.pricing', 'site.about', 'site.contact'] as $name) {
            $response->assertSee('<loc>'.route($name).'</loc>', false);
        }

        foreach (\App\Support\SiteFeatures::slugs() as $slug) {
            $response->assertSee('<loc>'.route('site.feature', $slug).'</loc>', false);
        }

        foreach (\App\Support\SiteIndustries::slugs() as $slug) {
            $response->assertSee('<loc>'.route('site.industry', $slug).'</loc>', false);
        }
        $this->assertMatchesRegularExpression('#<lastmod>\d{4}-\d{2}-\d{2}</lastmod>#', $response->getContent());
        $response->assertDontSee('signup/complete');
    }
}
