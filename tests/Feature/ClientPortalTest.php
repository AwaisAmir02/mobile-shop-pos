<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\ClientAccess;
use App\Actions\Deliverables;
use App\Actions\Projects;
use App\Actions\ProjectTasks;
use App\Enums\BusinessGroup;
use App\Enums\DeliverableStatus;
use App\Models\ClientLogin;
use App\Models\Customer;
use App\Models\Deliverable;
use App\Models\Employee;
use App\Models\Plan;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * An agency's client portal (agency round, A4): a client signs in with its
 * own login, sees its own projects, work and invoices and nothing of the
 * agency's inside, and approves or asks for changes.
 */
class ClientPortalTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    private string $code;

    private ClientLogin $login;

    private Customer $other;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('deliverables');
        $this->openCompany('agency');
        $this->code = ClientAccess::portalCode($this->shop);
        $this->login = ClientAccess::saveLogin($this->client, ['name' => 'Hamza Ali', 'login' => '0300 111 2222', 'password' => 'hamza-store']);
        $this->other = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Sana', 'business_name' => 'Sana Textiles']);
        $this->project = $this->start($this->client, 'Online store');
    }

    private function start(Customer $client, string $name): Project
    {
        return Projects::create($this->shop->id, $client->id, $name, null, '2027-02-28', 'Internal: tight margin', [['title' => 'Design', 'amount' => 40000], ['title' => 'Launch', 'amount' => 60000]], $this->owner->id);
    }

    private function milestone(string $title, ?Project $project = null): ProjectMilestone
    {
        return ($project ?? $this->project)->milestones()->where('title', $title)->sole();
    }

    private function hand(Project $project, string $title = 'Home page'): Deliverable
    {
        return Deliverables::add($project, $this->milestone('Design', $project)->id, $title, UploadedFile::fake()->createWithContent($title.'.zip', 'the work'), null, 'Look at the header', $this->owner->id);
    }

    private function signIn(string $login = '03001112222', string $password = 'hamza-store'): void
    {
        Auth::guard('web')->logout();
        $this->post(route('client.sign-in', $this->code), ['login' => $login, 'password' => $password])->assertRedirect(route('client.projects', $this->code));
    }

    public function test_a_client_sees_only_its_own_and_nothing_from_inside_the_agency(): void
    {
        $person = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Secret Designer', 'rate' => 208000, 'joined_on' => '2026-01-01']);
        ProjectTasks::save($this->project, null, ['title' => 'Secret task', 'employeeId' => $person->id], $this->owner->id);
        $theirs = $this->start($this->other, 'Hidden project');
        $mine = $this->hand($this->project);
        $hidden = $this->hand($theirs, 'Hidden work');
        $invoice = Projects::billMilestone($this->milestone('Design'), $this->owner->id);
        $hiddenInvoice = Projects::billMilestone($this->milestone('Design', $theirs), $this->owner->id);

        $this->assertSame('lahore-steel-agency', $this->code);
        $this->get(route('client.projects', $this->code))->assertRedirect(route('client.login', $this->code));
        $this->signIn('+92 300 1112222');

        $this->get(route('client.projects', $this->code))->assertOk()->assertSee('Hamza Traders')->assertSee('Online store')->assertSee('1 of 2 milestones done')->assertSee('1 waiting for you')->assertDontSee('Hidden');
        $page = $this->get(route('client.project', [$this->code, $this->project->id]))->assertOk()
            ->assertSeeInOrder(['Design', 'Rs 40,000.00', 'Billed', 'Launch', 'In progress', 'Home page', 'Waiting for you', 'Look at the header']);

        foreach (['Secret', 'tight margin', 'Hidden', $this->owner->name] as $inside) {
            $page->assertDontSee($inside);
        }

        $this->assertSame('the work', $this->get(route('client.file', [$this->code, $mine->versions()->value('id')]))->assertOk()->assertHeader('Content-Type', 'application/octet-stream')->streamedContent());
        $this->get(route('client.invoices', $this->code))->assertOk()->assertSee($invoice->invoiceNumber())->assertSee('Rs 40,000.00 to pay')->assertDontSee($hiddenInvoice->invoiceNumber());
        $this->get(route('client.invoice', [$this->code, $invoice->id]))->assertOk()->assertDownload($invoice->invoiceNumber().'.pdf');

        // Another client's are like they never existed.
        $this->get(route('client.project', [$this->code, $theirs->id]))->assertNotFound();
        $this->get(route('client.file', [$this->code, $hidden->versions()->value('id')]))->assertNotFound();
        $this->get(route('client.invoice', [$this->code, $hiddenInvoice->id]))->assertNotFound();
        $this->post(route('client.answer', [$this->code, $hidden->id]), ['version' => $hidden->versions()->value('id'), 'answer' => 'approve'])->assertNotFound();
        Deliverables::setApprovalRequired($theirs, true);
        $this->post(route('client.milestone.approve', [$this->code, $theirs->id, $this->milestone('Launch', $theirs)->id]))->assertNotFound();
        $this->post(route('client.milestone.approve', [$this->code, $this->project->id, $this->milestone('Launch', $theirs)->id]))->assertNotFound();
        $this->assertSame([DeliverableStatus::Waiting, null], [$hidden->fresh()->status, $this->milestone('Launch', $theirs)->approved_at]);

        // It opens no staff screen, and a cancelled invoice is gone.
        $this->get(route('dashboard'))->assertRedirect();
        $this->get(route('projects.file', $mine->versions()->value('id')))->assertRedirect();
        $this->actingAs($this->owner);
        CancelSale::handle($invoice, $this->owner->id, 'Wrong');
        $this->get(route('client.invoices', $this->code))->assertDontSee($invoice->invoiceNumber());
    }

    public function test_the_client_approves_and_asks_for_changes(): void
    {
        Deliverables::setApprovalRequired($this->project, true);
        $work = $this->hand($this->project);
        $first = $work->versions()->value('id');
        $answer = fn (array $data) => $this->from(route('client.project', [$this->code, $this->project->id]))->post(route('client.answer', [$this->code, $work->id]), $data);
        $this->signIn();

        $answer(['version' => $first, 'answer' => 'changes'])->assertSessionHasErrors('feedback');
        $answer(['version' => $first, 'answer' => 'changes', 'feedback' => 'Bigger logo'])->assertSessionHasNoErrors();
        $version = $work->versions()->sole();
        $this->assertSame([DeliverableStatus::ChangesRequested, 'Hamza Ali', 'Bigger logo', $this->login->id, null], [$version->decision, $version->decided_name, $version->feedback, $version->client_login_id, $version->decided_by]);

        // A new version came in while the old page was open: the answer isn't taken for it.
        $second = Deliverables::addVersion($work, null, 'https://figma.com/x', null, $this->owner->id);
        $answer(['version' => $first, 'answer' => 'approve'])->assertSessionHasErrors('deliverable');
        $answer(['version' => $second->id, 'answer' => 'approve', 'feedback' => 'Lovely'])->assertSessionHasNoErrors();
        $this->assertSame([true, 'Lovely'], [$work->fresh()->isApproved(), $second->fresh()->feedback]);

        // A milestone with nothing on it, approved itself; then both can be billed, by the agency.
        $this->get(route('client.project', [$this->code, $this->project->id]))->assertOk()->assertSee('data-approve-milestone', false)->assertSee('Earlier versions (1)');
        $this->post(route('client.milestone.approve', [$this->code, $this->project->id, $this->milestone('Launch')->id]))->assertSessionHas('done');
        $this->assertSame(['Hamza Ali', $this->login->id], [$this->milestone('Launch')->approved_name, $this->milestone('Launch')->client_login_id]);
        $this->assertSame([null, null], $this->project->milestones()->pluck('sale_id')->all());
        Projects::billMilestone($this->milestone('Design'), $this->owner->id);
        Projects::billMilestone($this->milestone('Launch'), $this->owner->id);

        // Staff see who answered, and a closed project takes no more answers.
        $late = $this->hand($this->start($this->client, 'Second'), 'Late work');
        Projects::complete($late->project);
        $this->post(route('client.answer', [$this->code, $late->id]), ['version' => $late->versions()->value('id'), 'answer' => 'approve'])->assertSessionHasErrors('deliverable');
        $this->actingAs($this->owner);
        Volt::test('projects.deliverables', ['project' => $this->project])->call('view', $work->id)->assertSee('(in the client portal)');
    }

    public function test_a_milestone_is_only_approved_where_the_project_waits_for_it(): void
    {
        $this->signIn();
        $this->get(route('client.project', [$this->code, $this->project->id]))->assertOk()->assertDontSee('data-approve-milestone', false);
        $this->post(route('client.milestone.approve', [$this->code, $this->project->id, $this->milestone('Launch')->id]))->assertNotFound();
    }

    public function test_wrong_tries_are_stopped_and_a_login_turned_off_is_out_at_once(): void
    {
        $this->signIn();
        $this->login->update(['is_active' => false]);
        Auth::guard('client')->forgetUser();
        $this->get(route('client.projects', $this->code))->assertRedirect(route('client.login', $this->code));

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('client.sign-in', $this->code), ['login' => '03001112222', 'password' => 'wrong'])->assertSessionHasErrors(['login' => 'That login or password isn\'t right.']);
        }

        $this->login->update(['is_active' => true]);
        $this->post(route('client.sign-in', $this->code), ['login' => '03001112222', 'password' => 'hamza-store'])->assertSessionHasErrors('login');
        $this->assertFalse(Auth::guard('client')->check());
    }

    public function test_changing_the_password_ends_other_sessions(): void
    {
        $this->signIn();
        $new = ['password' => 'new-store-1', 'password_confirmation' => 'new-store-1'];
        $this->post(route('client.password', $this->code), ['current' => 'nope'] + $new)->assertSessionHasErrors('current');
        $this->post(route('client.password', $this->code), ['current' => 'hamza-store'] + $new)->assertSessionHasNoErrors();
        $this->get(route('client.account', $this->code))->assertOk();

        ClientAccess::saveLogin($this->client, ['name' => 'Hamza Ali', 'login' => '03001112222', 'password' => 'from-office'], $this->login->fresh());
        Auth::forgetGuards();
        $this->get(route('client.projects', $this->code))->assertRedirect(route('client.login', $this->code));
    }

    public function test_it_belongs_to_one_agency_and_closes_with_it(): void
    {
        $this->signIn();
        $second = Shop::create(['name' => 'Lahore Steel agency', 'business_category' => 'agency']);
        $code = ClientAccess::portalCode($second);
        $this->assertNotSame($this->code, $code);
        $this->get(route('client.projects', $code))->assertRedirect(route('client.login', $code));
        $this->post(route('client.sign-in', $code), ['login' => '03001112222', 'password' => 'hamza-store'])->assertSessionHasErrors('login');
        $this->get(route('client.projects', $this->code))->assertOk();

        // Staff of another agency on the same browser change nothing.
        $this->actingAs(User::factory()->create(['shop_id' => $second->id, 'is_owner' => true]));
        $this->get(route('client.projects', $this->code))->assertOk()->assertSee('Online store');

        $this->get(route('client.login', 'nobody-here'))->assertNotFound();
        $this->get('/robots.txt')->assertSee('Disallow: /client/');
        $this->shop->forceFill(['business_category' => 'manufacturer'])->save();
        $this->get(route('client.projects', $this->code))->assertNotFound();
        $this->shop->forceFill(['business_category' => 'agency', 'deactivated_at' => now()])->save();
        $this->get(route('client.login', $this->code))->assertNotFound();
    }

    public function test_the_portal_is_a_plan_row_an_admin_ticks(): void
    {
        $plan = Plan::create(['business_group' => BusinessGroup::Company, 'name' => 'Agency basic', 'price' => 3000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => [], 'feature_flags' => ['tool:projects' => true, 'tool:client_portal' => false], 'trial_days' => 0, 'is_active' => true]);
        $this->shop->update(['plan_id' => $plan->id, 'plan_type' => 'monthly', 'subscription_status' => 'active']);
        $this->actingAs(User::find($this->owner->id));
        $this->get(route('client.login', $this->code))->assertNotFound();
        $this->get(route('customers.show', $this->client))->assertOk()->assertDontSee('data-client-access', false);

        $plan->update(['feature_flags' => ['tool:projects' => true, 'tool:client_portal' => true]]);
        $this->signIn();
        $this->get(route('client.projects', $this->code))->assertOk()->assertSee('Online store');

        // Turned off again, or projects taken away, and a client already signed in is out at once.
        foreach ([['tool:projects' => true, 'tool:client_portal' => false], ['tool:projects' => false, 'tool:client_portal' => true]] as $flags) {
            $plan->update(['feature_flags' => $flags]);
            $this->get(route('client.projects', $this->code))->assertNotFound();
            $this->get(route('client.login', $this->code))->assertNotFound();
        }
        $this->actingAs(User::find($this->owner->id));
        Volt::test('customers.client-access', ['customerId' => $this->client->id])->assertNotFound();
    }

    public function test_staff_give_access_from_the_clients_page(): void
    {
        $this->get(route('customers.show', $this->client))->assertOk()->assertSee('data-client-access', false)->assertSee('/client/lahore-steel-agency');
        $page = Volt::test('customers.client-access', ['customerId' => $this->other->id])
            ->call('editLogin')->set('name', 'Sana')->set('login', '03001112222')->set('password', 'short')->call('saveLogin')->assertHasErrors(['login', 'password'])
            ->set('login', 'Sana@Example.com')->set('password', 'sana-textiles')->call('saveLogin')->assertHasNoErrors()->assertSee('sana@example.com');
        $page->call('editLogin', ClientLogin::where('login', 'sana@example.com')->value('id'))->set('isActive', false)->call('saveLogin')->assertHasNoErrors();
        $this->assertFalse(ClientLogin::where('login', 'sana@example.com')->sole()->is_active);

        // Without Sales it can be seen and not changed; a factory has none of it.
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Desk', 'permissions' => ['customers']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]));
        Volt::test('customers.client-access', ['customerId' => $this->other->id])->assertDontSee('Add Login')->call('editLogin')->assertForbidden();
        $this->shop->update(['business_category' => 'manufacturer']);
        $this->actingAs($this->owner->fresh())->get(route('customers.show', $this->client))->assertOk()->assertDontSee('data-client-access', false);
    }
}
