<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The site's Terms and Privacy pages: linked from every page, in the sitemap, and honest about not being lawyer-reviewed. */
class LegalPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_terms_and_privacy_open_and_are_linked_from_the_footer_and_sitemap(): void
    {
        foreach (['site.terms' => 'Terms of Service', 'site.privacy' => 'Privacy Policy'] as $route => $title) {
            $this->get(route($route))->assertOk()->assertSee($title)->assertSee('data-legal-notice', false)
                ->assertSee('It is not a substitute for a lawyer\'s review', false);
        }

        $this->get(route('home'))->assertSee(route('site.terms'), false)->assertSee(route('site.privacy'), false);
        $this->get(route('site.sitemap'))->assertSee(route('site.terms'), false)->assertSee(route('site.privacy'), false);
    }

    public function test_the_privacy_policy_states_the_patient_and_child_rules(): void
    {
        $this->get(route('site.privacy'))
            ->assertSee('code sent to their own phone')
            ->assertSee('never sent marketing')
            ->assertSee('kept indefinitely and never deleted automatically');
    }

    public function test_the_health_group_has_its_industry_pages(): void
    {
        $this->get(route('site.industry', 'hospitals-clinics'))->assertOk()->assertSee('Hospitals &amp; Clinics', false);
        $this->get(route('site.industry', 'clinic'))->assertOk()->assertSee('OPD tokens');
        $this->get(route('site.industry', 'hospital'))->assertOk()->assertSee('Discharge summary');
    }
}
