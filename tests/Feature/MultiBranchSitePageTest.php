<?php

namespace Tests\Feature;

use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MultiBranchSitePageTest extends TestCase
{
    use RefreshDatabase;

    /** Wording that would describe stock per branch as always on, or as shared with no choice. */
    private const OVERCLAIMS = ['one stock pool', 'stock stay shared', 'stock stays shared', 'stock are shared', 'same catalog and stock', 'products and stock stay shared', 'per-branch stock by default', 'every branch has its own stock'];

    public function test_the_multi_branch_page_describes_stock_per_branch_as_opt_in(): void
    {
        $feature = SiteFeatures::find('multi-branch');
        $this->assertSame('branches', $feature['anchor']);
        $this->assertSame('New', $feature['badge']);

        $response = $this->get('/features/multi-branch')->assertOk()
            ->assertSee('One business, every location, one account')
            ->assertSee('role="note"', false)
            ->assertSee('is built and off until you switch it on')
            ->assertSee('One catalog, stock your way')
            ->assertSee('Transfers between branches')
            ->assertSee('Stock by branch')
            ->assertSee('Returns at any branch')
            ->assertSee('Each branch keeps its own records')
            ->assertSee('Staff tied to their branch')
            ->assertSee('Switch branch in one click')
            ->assertSee('Branches side by side')
            ->assertSee('One balance per customer')
            ->assertSee('Grows with your plan');

        foreach ($feature['related'] as $related) {
            $response->assertSee('href="'.route('site.feature', $related).'"', false);
        }
    }

    /** Round B (2026-12-07): stock per branch is built but off until the owner switches it on, so wherever the site mentions it, it says so. */
    public function test_every_mention_of_stock_per_branch_says_it_is_switched_on(): void
    {
        $pages = ['/', '/features', '/industries', '/pricing', '/about', '/contact', ...array_map(fn ($slug) => '/features/'.$slug, SiteFeatures::slugs()), ...array_map(fn ($slug) => '/industries/'.$slug, \App\Support\SiteIndustries::slugs())];
        foreach ($pages as $path) {
            $text = strtolower(html_entity_decode(strip_tags($this->get($path)->getContent())));

            foreach (self::OVERCLAIMS as $claim) {
                $this->assertStringNotContainsString($claim, $text, "{$path} says “{$claim}”");
            }
            if (str_contains($text, 'stock per branch')) {
                $this->assertMatchesRegularExpression('/switch(ed)? (it )?on|switch on/', $text, "{$path} mentions stock per branch without saying it's switched on");
            }
        }

        $this->get('/')->assertSee('until you switch on stock per branch');
        $this->get('/pricing/retail')->assertSee('until you switch on stock per branch in Settings');
        $this->get('/about')->assertSee('when you switch it on, their own stock');
    }

    public function test_multi_branch_is_woven_through_the_site(): void
    {
        $page = route('site.feature', 'multi-branch');

        $home = $this->get('/')->assertOk()->assertSee('One account for every location you run')->assertSee('Online sellers with a warehouse')->assertSee('Companies with several offices');
        $home->assertSee('href="'.$page.'"', false);
        $this->assertSame(2, substr_count($home->getContent(), '>Multi-branch</span>'), 'Once in the marquee, once in its hidden loop copy.');

        $this->get('/features')->assertOk()->assertSee('id="branches" href="'.$page.'"', false);
        $this->get('/features/reports')->assertSee('href="'.$page.'"', false);
        $this->get('/pricing')->assertOk()->assertSee('Can I run more than one branch?');
        $this->get('/sitemap.xml')->assertSee('<loc>'.$page.'</loc>', false);
    }
}
