<?php

namespace Tests\Feature;

use App\Actions\Enquiries;
use App\Actions\Proposals;
use App\Enums\CompanyTool;
use App\Enums\EnquiryOutcome;
use App\Enums\EnquiryStatus;
use App\Enums\ProposalStatus;
use App\Models\Customer;
use App\Models\Enquiry;
use App\Models\Project;
use App\Models\Proposal;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Support\CompanyPlanRows;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency's proposals (agency round, A2): written section by section for a
 * client or someone who isn't one yet, accepted on a private link with a typed
 * name, locked from then on, and started as a project.
 */
class ProposalsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
    }

    protected function propose(array $data = [], ?Proposal $proposal = null): Proposal
    {
        return Proposals::save($proposal, $this->shop->id, $data + [
            'title' => 'Online store',
            'clientName' => 'Sana Malik',
            'clientBusiness' => 'Malik Textiles',
            'clientPhone' => '0300 1112223',
            'dueOn' => '2027-02-28',
            'validUntil' => '2026-12-20',
            'sections' => [
                ['title' => 'Design', 'body' => "Home page\nProduct page", 'amount' => '40000'],
                ['title' => 'Build', 'body' => 'The store itself', 'amount' => '160000'],
                ['title' => 'Not included', 'body' => 'Photography', 'amount' => ''],
            ],
        ], $this->owner->id);
    }

    /** Accepts it on its link, the way the client does. */
    protected function acceptOnLink(Proposal $proposal, array $data = [])
    {
        return $this->from(route('proposal.show', $proposal->token))->post(route('proposal.accept', $proposal->token), $data + ['name' => 'Sana Malik', 'agree' => '1', 'version' => $proposal->fresh('sections')->version()]);
    }

    protected function assertRefused(string $key, \Closure $do): void
    {
        try {
            $do();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail('Should have been refused on '.$key.'.');
    }

    public function test_the_client_accepts_on_the_link_without_a_login(): void
    {
        $proposal = $this->propose();
        Auth::logout();

        $this->get(route('proposal.show', $proposal->token))->assertOk()
            ->assertSee('Online store')->assertSee('PRO-0001')->assertSee('Malik Textiles (Sana Malik)')
            ->assertSeeInOrder(['Design', 'Rs 40,000.00', 'Build', 'Rs 160,000.00', 'Not included', 'Photography', 'Rs 200,000.00'])
            ->assertSee('28 Feb 2027')->assertSee('noindex', false)->assertHeader('Cache-Control', 'no-store, private');

        Carbon::setTestNow('2026-12-15 20:30:00'); // already the 16th in Pakistan
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->acceptOnLink($proposal, ['name' => '  Sana   Malik '])->assertRedirect(route('proposal.show', $proposal->token))->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame(
            [ProposalStatus::Accepted, 'Sana Malik', '2026-12-16', '203.0.113.9', '2026-12-15 20:30:00'],
            [$proposal->status, $proposal->accepted_name, $proposal->accepted_on->toDateString(), $proposal->accepted_ip, $proposal->accepted_at->toDateTimeString()],
        );
        // The page shows who and when, and leaves the IP address to the agency.
        $this->get(route('proposal.show', $proposal->token))->assertOk()->assertSee('Accepted by Sana Malik on 16 Dec 2026')->assertDontSee('203.0.113.9')->assertDontSee('data-proposal-accept>', false);

        // Pressed again, or by someone else: the first record stands.
        $this->acceptOnLink($proposal, ['name' => 'Somebody Else'])->assertRedirect();
        $this->assertSame('Sana Malik', $proposal->fresh()->accepted_name);
    }

    public function test_it_takes_a_real_name_a_tick_and_the_version_they_read(): void
    {
        $proposal = $this->propose();

        $this->acceptOnLink($proposal, ['name' => ''])->assertSessionHasErrors('name');
        $this->acceptOnLink($proposal, ['name' => '..'])->assertSessionHasErrors('name');
        $this->acceptOnLink($proposal, ['agree' => null])->assertSessionHasErrors('agree');

        // Changed after they opened it.
        $read = $proposal->fresh('sections')->version();
        $this->propose(['sections' => [['title' => 'Design', 'amount' => 90000]]], $proposal);
        $this->acceptOnLink($proposal, ['version' => $read])->assertSessionHasErrors('name');
        $this->assertTrue($proposal->fresh()->isOpen());

        $this->acceptOnLink($proposal)->assertSessionHasNoErrors();
        $this->assertFalse($proposal->fresh()->isOpen());
    }

    public function test_expired_and_withdrawn_ones_cant_be_accepted(): void
    {
        $proposal = $this->propose();

        // Its last day counts, by the calendar in Pakistan.
        Carbon::setTestNow('2026-12-20 18:00:00');
        $this->assertFalse($proposal->fresh()->isExpired());
        Carbon::setTestNow('2026-12-20 19:30:00');
        $this->assertTrue($proposal->fresh()->isExpired());
        $this->get(route('proposal.show', $proposal->token))->assertOk()->assertSee('was open until 20 Dec 2026')->assertDontSee('data-proposal-accept>', false);
        $this->acceptOnLink($proposal)->assertSessionHasErrors('name');

        // A later date opens it again.
        $this->propose(['validUntil' => '2027-01-15'], $proposal);
        $this->get(route('proposal.show', $proposal->token))->assertSee('data-proposal-accept', false);

        Proposals::withdraw($proposal);
        $this->get(route('proposal.show', $proposal->token))->assertOk()->assertSee('withdrawn')->assertDontSee('Rs 40,000.00');
        $this->acceptOnLink($proposal);
        $this->assertSame([ProposalStatus::Withdrawn, null], [$proposal->fresh()->status, $proposal->fresh()->accepted_name]);
        $this->assertRefused('proposal', fn () => $this->propose([], $proposal));
    }

    public function test_an_accepted_one_is_locked(): void
    {
        $proposal = $this->propose();
        $this->acceptOnLink($proposal);

        $this->assertRefused('proposal', fn () => $this->propose(['title' => 'Something else'], $proposal));
        $this->assertRefused('proposal', fn () => Proposals::withdraw($proposal));
        Volt::test('proposals.index')->call('openForm', $proposal->id)->assertNotDispatched('open-modal')
            ->call('withdraw', $proposal->id);
        $this->assertSame(['Online store', ProposalStatus::Accepted], [$proposal->fresh()->title, $proposal->fresh()->status]);
    }

    public function test_each_priced_section_becomes_a_milestone(): void
    {
        $proposal = $this->propose();
        $this->assertRefused('convert', fn () => Proposals::toProject($proposal, null, null, $this->owner->id));
        $this->acceptOnLink($proposal);
        $this->assertFalse(Customer::where('name', 'Sana Malik')->exists());

        $project = Proposals::toProject($proposal, null, null, $this->owner->id);

        $this->assertSame(['Online store', '2027-02-28', null], [$project->name, $project->due_on->toDateString(), $project->currency]);
        $this->assertSame([['Design', 40000.0], ['Build', 160000.0]], $project->milestones()->get()->map(fn ($m) => [$m->title, (float) $m->amount])->all());
        // The prospect is a client now.
        $this->assertSame(['Sana Malik', 'Malik Textiles', '0300 1112223'], [$project->customer->name, $project->customer->business_name, $project->customer->phone]);
        $this->assertSame([$project->id, $project->customer_id], [$proposal->fresh()->project_id, $proposal->fresh()->customer_id]);

        $this->assertRefused('convert', fn () => Proposals::toProject($proposal, null, null, $this->owner->id));
        $this->assertSame(1, Project::count());
    }

    public function test_a_client_or_a_known_phone_is_not_added_twice(): void
    {
        $forClient = $this->propose(['customerId' => $this->client->id]);
        $this->assertSame([$this->client->id, 'Hamza Ali', 'Hamza Traders'], [$forClient->customer_id, $forClient->client_name, $forClient->client_business]);
        $known = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Sana', 'phone' => '+92 300 1112223']);
        $byPhone = $this->propose();
        $before = Customer::count();

        foreach ([$forClient, $byPhone] as $proposal) {
            $this->acceptOnLink($proposal);
        }

        $this->assertSame($this->client->id, Proposals::toProject($forClient, 'Store', null, $this->owner->id)->customer_id);
        $this->assertSame($known->id, Proposals::toProject($byPhone, null, null, $this->owner->id)->customer_id);
        $this->assertSame($before, Customer::count());
    }

    public function test_a_foreign_proposal_needs_a_rate_to_start(): void
    {
        $this->shop->update(['sales_tax_enabled' => true, 'sales_tax_rate' => 18]);
        $rupees = $this->propose();
        $dollars = $this->propose(['currency' => 'USD', 'sections' => [['title' => 'Website', 'amount' => 1500]]]);

        // Rupee work shows the sales tax its bills will carry; foreign work carries none.
        $this->get(route('proposal.show', $rupees->token))->assertSee('Rs 36,000.00');
        $this->get(route('proposal.show', $dollars->token))->assertSee('USD 1,500.00')->assertDontSee('18%');

        $this->acceptOnLink($dollars);
        $this->assertRefused('exchangeRate', fn () => Proposals::toProject($dollars, null, '', $this->owner->id));
        $this->assertNull($dollars->fresh()->project_id);

        $project = Proposals::toProject($dollars, null, '280', $this->owner->id);
        $this->assertSame(['USD', 280.0], [$project->currency->value, (float) $project->exchange_rate]);
    }

    public function test_what_it_refuses_to_save(): void
    {
        foreach ([
            'title' => ['title' => ' '],
            'clientName' => ['clientName' => ''],
            'clientEmail' => ['clientEmail' => 'not an email'],
            'customerId' => ['customerId' => 999999],
            'dueOn' => ['dueOn' => '2027-02-30'],
            'sections' => ['sections' => [['title' => 'Only words', 'body' => 'x']]],
            'sections.0.title' => ['sections' => [['title' => '', 'amount' => 100]]],
            'sections.1.amount' => ['sections' => [['title' => 'Design', 'amount' => 100], ['title' => 'Build', 'amount' => -5]]],
            'currency' => ['currency' => 'XXX'],
        ] as $key => $data) {
            $this->assertRefused($key, fn () => $this->propose($data));
        }

        $this->assertSame(0, Proposal::count());
    }

    public function test_the_screen_writes_sends_and_starts_one(): void
    {
        Volt::test('proposals.index')->call('openForm')
            ->set('title', 'Mobile app')->call('save')->assertHasErrors('customerId')
            ->set('customerId', (string) $this->client->id)
            ->set('sections.0', ['title' => 'App', 'body' => 'Android and iPhone', 'amount' => '500000'])
            ->call('addSection')->set('sections.1.title', 'Support')
            ->call('save')->assertHasNoErrors()->assertDispatched('open-modal', name: 'proposal-view')
            ->assertSee(route('proposal.show', Proposal::sole()->token), false)->assertSee('Rs 500,000.00');

        $proposal = Proposal::sole();
        $this->get(route('proposals.index'))->assertOk()->assertSee('Mobile app')->assertSee('Hamza Traders');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->acceptOnLink($proposal, ['name' => 'Hamza Ali']);

        Livewire::withQueryParams(['show' => 'done', 'open' => $proposal->id])->test('proposals.index')
            ->assertSee('203.0.113.9')->assertSee('10 Dec 2026, 1:00:00 PM')
            ->set('projectName', 'Hamza app')->call('startProject')->assertHasNoErrors();
        $this->assertSame('Hamza app', $proposal->fresh()->project->name);
        $this->get(route('proposals.index', ['show' => 'done']))->assertOk()->assertSee('PRJ-0001');
    }

    public function test_an_enquiry_stays_open_until_the_client_accepts(): void
    {
        $enquiry = Enquiry::create(['shop_id' => $this->shop->id, 'number' => 1, 'name' => 'Sana Malik', 'phone' => '03001112223', 'interest' => 'Online store', 'source' => 'whatsapp', 'status' => 'open']);
        $this->get(route('enquiries.index'))->assertOk()->assertSee(route('proposals.index', ['enquiry' => $enquiry->id]), false);

        Livewire::withQueryParams(['enquiry' => $enquiry->id])->test('proposals.index')
            ->assertSet('who', 'new')->assertSet('clientName', 'Sana Malik')->assertSet('title', 'Online store')
            ->set('sections.0', ['title' => 'Store', 'body' => '', 'amount' => '100000'])
            ->call('save')->assertHasNoErrors();

        $proposal = Proposal::sole();
        $this->assertSame([$enquiry->id, EnquiryStatus::Open], [$proposal->enquiry_id, $enquiry->fresh()->status]);
        $this->assertFalse(Customer::where('name', 'Sana Malik')->exists());

        $this->acceptOnLink($proposal);
        $enquiry->refresh();
        $this->assertSame([EnquiryStatus::Won, EnquiryOutcome::Proposal, $proposal->id], [$enquiry->status, $enquiry->outcome, $enquiry->outcome_id]);
        $this->assertTrue($enquiry->outcomeDocument()->is($proposal));
        Livewire::withQueryParams(['show' => 'won'])->test('enquiries.index')->assertSee('PRO-0001');

        // One lost in the meantime doesn't stop the client accepting.
        $other = Enquiry::create(['shop_id' => $this->shop->id, 'number' => 2, 'name' => 'Omar', 'phone' => '03004445556', 'source' => 'whatsapp', 'status' => 'open']);
        $second = $this->propose(['enquiryId' => $other->id]);
        Enquiries::lose($other, 'No reply');
        $this->acceptOnLink($second)->assertSessionHasNoErrors();
        $this->assertSame([ProposalStatus::Accepted, EnquiryStatus::Lost], [$second->fresh()->status, $other->fresh()->status]);
    }

    public function test_who_can_open_the_screen_and_the_link(): void
    {
        $proposal = $this->propose();
        $this->get('/p/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/p/short')->assertNotFound();
        $this->get('/robots.txt')->assertSee('Disallow: /p/');

        // Another agency can't see it, change it or read its enquiry.
        $other = Shop::create(['name' => 'Other agency', 'business_category' => 'agency']);
        $stranger = User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]);
        $this->actingAs($stranger);
        $this->get(route('proposals.index'))->assertOk()->assertDontSee('PRO-0001')->assertDontSee('Malik Textiles');
        Livewire::withQueryParams(['open' => $proposal->id])->test('proposals.index')->assertSet('viewingId', null);

        // Sales access only; the tool is an agency's.
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Projects', 'permissions' => ['projects']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]));
        $this->get(route('proposals.index'))->assertForbidden();
        $factory = Shop::create(['name' => 'Factory', 'business_category' => 'manufacturer']);
        $this->actingAs(User::factory()->create(['shop_id' => $factory->id, 'is_owner' => true]));
        $this->get(route('proposals.index'))->assertNotFound();
    }

    public function test_it_starts_unticked_on_the_company_plans_there_were(): void
    {
        $id = DB::table('plans')->insertGetId(['business_group' => 'company', 'name' => 'Agency', 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => '{"tool:projects":true}', 'trial_days' => 0, 'is_active' => 1]);
        CompanyPlanRows::untick('tool:proposals');

        $this->assertEquals(['tool:projects' => true, 'tool:proposals' => false], json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true));
        $this->assertTrue($this->shop->fresh()->usesTool(CompanyTool::Proposals));
    }
}
