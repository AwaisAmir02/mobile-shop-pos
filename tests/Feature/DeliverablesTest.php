<?php

namespace Tests\Feature;

use App\Actions\DeleteShop;
use App\Actions\Deliverables;
use App\Actions\Projects;
use App\Enums\BusinessGroup;
use App\Enums\DeliverableStatus;
use App\Exceptions\UsageLimitReached;
use App\Mail\DeliverableFilesExpiringMail;
use App\Models\Deliverable;
use App\Models\DeliverableVersion;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Support\CompanyPlanRows;
use App\Support\PlanCatalogue;
use App\Support\PlanCounters;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * What an agency hands over on a project (agency round, A3): files and links
 * in versions, approved or sent back; a project that is billed only once the
 * client approves; the plan's storage; and files removed a year after the
 * project closes, never without a warning first.
 */
class DeliverablesTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('deliverables');
        $this->openCompany('agency');
        $this->project = Projects::create($this->shop->id, $this->client->id, 'Online store', null, null, null, [['title' => 'Design', 'amount' => 40000], ['title' => 'Launch', 'amount' => 60000]], $this->owner->id);
    }

    protected function milestone(string $title): ProjectMilestone
    {
        return $this->project->milestones()->where('title', $title)->sole();
    }

    protected function hand(string $title, ?string $milestone = 'Design', ?UploadedFile $file = null): Deliverable
    {
        return Deliverables::add($this->project, $milestone !== null ? $this->milestone($milestone)->id : null, $title, $file ?? UploadedFile::fake()->createWithContent('home page.zip', 'zip contents'), null, null, $this->owner->id);
    }

    protected function approve(Deliverable $deliverable): void
    {
        Deliverables::approve($deliverable, $deliverable->versions()->value('id'), 'Hamza Ali', $this->owner->id);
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

    /** Signs in a new staff user with these screens, on the project's team or not. */
    protected function staff(array $permissions, bool $ownOnly = false, bool $onTeam = false): User
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Role '.uniqid(), 'permissions' => $permissions, 'own_projects_only' => $ownOnly]);
        $user = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $person = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'rate' => 1000, 'joined_on' => '2026-01-01', 'user_id' => $user->id]);
        Projects::setTeam($this->project, $onTeam ? [$person->id] : []);
        $this->actingAs($user);

        return $user;
    }

    public function test_versions_keep_what_the_client_said_about_each(): void
    {
        $deliverable = $this->hand('Home page');
        $first = $deliverable->versions()->sole();
        Storage::disk('deliverables')->assertExists($first->path);
        $this->assertSame(['home page.zip', 12, DeliverableStatus::Waiting], [$first->file_name, $first->file_size, $deliverable->status]);

        Deliverables::requestChanges($deliverable, $first->id, 'Hamza Ali', 'Bigger logo', $this->owner->id);
        $this->assertSame(DeliverableStatus::ChangesRequested, $deliverable->fresh()->status);
        $this->assertRefused('deliverable', fn () => $this->approve($deliverable));

        $second = Deliverables::addVersion($deliverable, null, 'https://www.figma.com/file/abc', 'Logo is bigger', $this->owner->id);
        $this->assertSame([2, 'figma.com', 0, DeliverableStatus::Waiting], [$second->number, $second->label(), $second->file_size, $deliverable->fresh()->status]);

        // An answer to the version before doesn't count for this one.
        $this->assertRefused('deliverable', fn () => Deliverables::approve($deliverable, $first->id, 'Hamza Ali', $this->owner->id));
        $this->approve($deliverable);

        $this->assertSame([DeliverableStatus::ChangesRequested, 'Bigger logo'], [$first->fresh()->decision, $first->fresh()->feedback]);
        $this->assertSame([DeliverableStatus::Approved, 'Hamza Ali', $this->owner->id], [$second->fresh()->decision, $second->fresh()->decided_name, $second->fresh()->decided_by]);
        $this->assertTrue($deliverable->fresh()->isApproved());
        $this->assertRefused('deliverable', fn () => Deliverables::remove($deliverable));
    }

    public function test_only_web_links_and_files_up_to_25_mb(): void
    {
        foreach (['', 'figma.com/file', 'javascript:alert(1)', 'ftp://example.com/x', 'file:///etc/passwd', 'data:text/html,hi'] as $url) {
            $this->assertRefused('url', fn () => Deliverables::add($this->project, null, 'Link', null, $url, null, $this->owner->id));
        }

        $this->assertRefused('file', fn () => $this->hand('Too big', null, UploadedFile::fake()->create('big.mp4', 25 * 1024 + 1)));
        $this->assertRefused('title', fn () => $this->hand(' '));
        $other = Projects::create($this->shop->id, $this->client->id, 'Other', null, null, null, [['title' => 'All', 'amount' => 1]], $this->owner->id);
        $this->assertRefused('milestoneId', fn () => Deliverables::add($this->project, $other->milestones()->sole()->id, 'X', UploadedFile::fake()->create('a.pdf', 1), null, null, $this->owner->id));

        // Nothing refused is left on the disk.
        $this->assertSame([0, []], [Deliverable::count(), Storage::disk('deliverables')->allFiles()]);
        $this->hand('Just fits', null, UploadedFile::fake()->create('ok.mp4', 25 * 1024));
        $this->assertSame(25600, config('livewire.temporary_file_upload.rules') === ['required', 'file', 'max:25600'] ? 25600 : 0);
    }

    public function test_a_milestone_waits_for_the_client_only_when_the_project_says_so(): void
    {
        $home = $this->hand('Home page');
        $this->hand('Notes', null);

        // Off by default: billing doesn't ask.
        $this->assertFalse($this->project->fresh()->client_approval_required);
        Deliverables::setApprovalRequired($this->project, true);

        $design = fn () => Projects::billMilestone($this->milestone('Design'), $this->owner->id);
        $this->assertRefused('milestone', $design);
        $logo = $this->hand('Logo');
        $this->approve($home);
        $this->assertRefused('milestone', $design); // the logo is still waiting
        $this->assertRefused('milestone', fn () => Deliverables::approveMilestone($this->milestone('Design'), 'Hamza Ali', $this->owner->id));
        $this->approve($logo);
        $this->assertTrue(Deliverables::isReady($this->milestone('Design')->load('deliverables')));

        // Approval bills nothing by itself, and a new version waits again.
        $this->assertNull($this->milestone('Design')->sale_id);
        Deliverables::addVersion($logo, UploadedFile::fake()->create('logo2.zip', 5), null, null, $this->owner->id);
        $this->assertRefused('milestone', $design);
        $this->approve($logo);
        $this->assertSame(40000.0, (float) $design()->total);

        // A milestone with nothing on it is approved itself.
        $launch = fn () => Projects::billMilestone($this->milestone('Launch'), $this->owner->id);
        $this->assertRefused('milestone', $launch);
        Deliverables::approveMilestone($this->milestone('Launch'), 'Hamza Ali', $this->owner->id);
        $this->assertSame(60000.0, (float) $launch()->total);
    }

    public function test_it_never_waits_when_the_plan_has_no_way_to_approve(): void
    {
        Deliverables::setApprovalRequired($this->project, true);
        $id = DB::table('plans')->insertGetId(['business_group' => 'company', 'name' => 'Small', 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => '{"tool:deliverables":false}', 'trial_days' => 0, 'is_active' => 1]);
        $this->shop->update(['plan_id' => $id]);

        $this->assertFalse(Deliverables::needsApproval($this->project->fresh()));
        $this->assertNotNull(Projects::billMilestone($this->milestone('Design'), $this->owner->id)->id);
        $this->actingAs($this->owner->fresh())->get(route('projects.show', $this->project))->assertOk()->assertDontSee('data-deliverables', false);
    }

    public function test_the_project_page_hands_over_approves_and_bills(): void
    {
        Volt::test('projects.show', ['project' => $this->project])->assertSee('any milestone, any time')
            ->call('requireApproval', true)->assertSee('Waiting for approval')->assertDontSee('data-bill-milestone', false)
            ->call('approveMilestone', $this->milestone('Launch')->id)->assertSee('Ready to bill');

        $page = Volt::test('projects.deliverables', ['project' => $this->project])->assertSee('Nothing handed over yet')
            ->call('openForm')->set('title', 'Home page')->set('milestoneId', (string) $this->milestone('Design')->id)
            ->call('save')->assertHasErrors('file')
            ->set('file', UploadedFile::fake()->create('big.zip', 25 * 1024 + 1))->call('save')->assertHasErrors('file')
            ->set('file', UploadedFile::fake()->create('home.zip', 10))->call('save')->assertHasNoErrors()->assertDispatched('deliverables-changed')
            ->assertSee('home.zip')->assertSee('Waiting for client');

        $id = Deliverable::sole()->id;
        $page->call('view', $id)->assertSet('clientName', 'Hamza Ali')
            ->call('requestChanges')->assertHasErrors('feedback')
            ->set('feedback', 'Bigger logo')->call('requestChanges')->assertHasNoErrors()->assertSee('Changes requested')
            ->call('openForm', $id)->set('source', 'link')->set('url', 'https://figma.com/x')->call('save')->assertHasNoErrors()
            ->call('view', $id)->call('approve')->assertHasNoErrors();

        $this->assertTrue(Deliverable::sole()->isApproved());
        Volt::test('projects.show', ['project' => $this->project->fresh()])->call('bill', $this->milestone('Design')->id);
        $this->assertTrue($this->milestone('Design')->isBilled());
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('Home page')->assertSee('rel="noopener noreferrer"', false);
    }

    public function test_who_can_see_download_and_approve(): void
    {
        $deliverable = $this->hand('Home page', 'Design', UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>'));
        $file = route('projects.file', $deliverable->versions()->sole());

        // A download, whatever it is: never a page in the browser.
        $response = $this->get($file)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->assertSame('<script>alert(1)</script>', $response->streamedContent());

        auth()->logout();
        $this->get($file)->assertRedirect(route('login'));

        // On the team with Projects access: sees it and adds to it, but can't approve.
        $this->staff(['projects'], ownOnly: true, onTeam: true);
        $this->get($file)->assertOk();
        Volt::test('projects.deliverables', ['project' => $this->project])->assertSee('Home page')
            ->call('view', $deliverable->id)->assertDontSee('data-approve>', false)->call('approve')->assertForbidden();
        Volt::test('projects.deliverables', ['project' => $this->project])->call('remove', $deliverable->id)->assertForbidden();
        $this->assertSame(DeliverableStatus::Waiting, $deliverable->fresh()->status);

        // Not on the team, no access to projects, another shop, and signed out.
        $this->staff(['projects'], ownOnly: true);
        $this->get($file)->assertNotFound();
        Volt::test('projects.deliverables', ['project' => $this->project])->assertNotFound();
        $this->staff(['inventory']);
        $this->get($file)->assertForbidden();
        $other = Shop::create(['name' => 'Other agency', 'business_category' => 'agency']);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
        $this->get($file)->assertNotFound();
    }

    public function test_files_count_towards_the_plans_storage(): void
    {
        $id = DB::table('plans')->insertGetId(['business_group' => 'company', 'name' => 'Studio', 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '{"tool:deliverables":1}', 'feature_flags' => '{"tool:deliverables":true}', 'trial_days' => 0, 'is_active' => 1]);
        $this->shop->update(['plan_id' => $id]);
        $row = PlanCatalogue::row(BusinessGroup::Company, 'tool:deliverables');
        $this->assertSame('1 GB of project files', $row->amountLabel(1));

        $big = $this->hand('Video');
        $big->versions()->update(['file_size' => PlanCounters::GB - 2048]);
        $this->assertSame(1, app(Entitlements::class)->rowUsage($this->shop->fresh(), $row));

        // Two more KB fit exactly; one byte more doesn't, and leaves no file behind.
        $this->hand('Fits', null, UploadedFile::fake()->create('fits.bin', 2));
        $before = count(Storage::disk('deliverables')->allFiles());

        try {
            $this->hand('Too much', null, UploadedFile::fake()->createWithContent('one.txt', 'x'));
            $this->fail('Should be over the plan.');
        } catch (UsageLimitReached $e) {
            $this->assertStringContainsString('1 GB of project files', $e->getMessage());
        }

        $this->assertSame([$before, 2], [count(Storage::disk('deliverables')->allFiles()), Deliverable::count()]);

        // A link takes no space. Removing an older version's file frees it.
        Deliverables::addVersion($big, null, 'https://vimeo.com/1', null, $this->owner->id);
        $old = $big->versions()->where('number', 1)->sole();
        $path = $old->path;
        $this->assertRefused('deliverable', fn () => Deliverables::removeOldFile($big->versions()->where('number', 2)->sole()));
        Deliverables::removeOldFile($old);
        Storage::disk('deliverables')->assertMissing($path);
        $this->assertSame(2048, PlanCounters::bytes($this->shop->id, 'tool:deliverables'));
        $this->hand('Now it fits', null, UploadedFile::fake()->createWithContent('one.txt', 'x'));
    }

    public function test_files_go_a_year_after_closing_and_never_without_a_warning(): void
    {
        Mail::fake();
        $deliverable = $this->hand('Home page');
        $this->approve($deliverable);
        Deliverables::addVersion($deliverable, null, 'https://figma.com/x', null, $this->owner->id);
        $path = $deliverable->versions()->where('number', 1)->value('path');
        Projects::complete($this->project); // 10 Dec 2026
        $this->assertRefused('deliverable', fn () => $this->hand('Late'));
        $this->assertSame('2027-12-10', Deliverables::filesKeptUntil($this->project->fresh())->toDateString());
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('removed after 10 Dec 2027');

        Carbon::setTestNow('2027-11-09 08:00:00');
        $this->artisan('deliverables:clean')->assertSuccessful();
        Mail::assertNothingQueued();

        Carbon::setTestNow('2027-11-10 08:00:00');
        $this->artisan('deliverables:clean')->assertSuccessful();
        Mail::assertQueued(DeliverableFilesExpiringMail::class, fn ($mail) => $mail->hasTo($this->owner->email) && $mail->projects === [['name' => 'PRJ-0001 · Online store', 'files' => 1, 'on' => '10 Dec 2027']]);

        Carbon::setTestNow('2027-12-09 08:00:00');
        $this->artisan('deliverables:clean')->assertSuccessful();
        Mail::assertQueuedCount(1); // told once
        Storage::disk('deliverables')->assertExists($path);

        Carbon::setTestNow('2027-12-10 08:00:01');
        $this->artisan('deliverables:clean')->assertSuccessful();
        Storage::disk('deliverables')->assertMissing($path);

        // What was handed over, the link and the approval stay.
        $first = $deliverable->versions()->where('number', 1)->sole();
        $this->assertSame([null, 'home page.zip', DeliverableStatus::Approved, 0], [$first->path, $first->file_name, $first->decision, $first->file_size]);
        $this->get(route('projects.file', $first))->assertNotFound();
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('https://figma.com/x', false)->assertDontSee('data-files-kept-until', false);
    }

    public function test_a_late_warning_still_gives_thirty_days_and_open_projects_keep_theirs(): void
    {
        Mail::fake();
        $this->hand('Home page');
        $open = $this->project;
        $this->project = Projects::create($this->shop->id, $this->client->id, 'Old site', null, null, null, [['title' => 'Design', 'amount' => 1]], $this->owner->id);
        $this->hand('Old page');
        Projects::cancel($this->project, null);

        // The scheduler was down for two years.
        Carbon::setTestNow('2028-12-10 08:00:00');
        $this->artisan('deliverables:clean')->assertSuccessful();
        $this->assertSame(2, DeliverableVersion::whereNotNull('path')->count());
        Mail::assertQueued(DeliverableFilesExpiringMail::class, fn ($mail) => $mail->projects[0]['on'] === '09 Jan 2029');

        Carbon::setTestNow('2029-01-09 08:00:01');
        $this->artisan('deliverables:clean')->assertSuccessful();
        $this->assertSame([1, 0], [Deliverables::stored($open)->count(), Deliverables::stored($this->project)->count()]);

        $html = (new DeliverableFilesExpiringMail($this->shop, [['name' => 'PRJ-0002 · Old site', 'files' => 1, 'on' => '09 Jan 2029']]))->render();
        $this->assertStringContainsString('Old site', $html);
    }

    public function test_the_nightly_backup_leaves_them_out_and_a_deleted_shop_takes_them_along(): void
    {
        $root = str_replace('\\', '/', (string) (require config_path('filesystems.php'))['disks']['deliverables']['root']);

        foreach (config('backup.include_paths') as $included) {
            $this->assertStringStartsNotWith(str_replace('\\', '/', storage_path($included)).'/', $root.'/');
        }

        $this->hand('Home page');
        $files = (new \ReflectionMethod(DeleteShop::class, 'filesFor'))->invoke(null, $this->shop, []);
        $this->assertContains(['disk' => 'deliverables', 'path' => (string) $this->shop->id, 'dir' => true], $files);
        $this->assertStringStartsWith($this->shop->id.'/', DeliverableVersion::sole()->path);
        $this->assertContains('deliverable_versions', DeleteShop::shopTables());
    }

    public function test_the_migration_unticks_it_with_a_placeholder_limit(): void
    {
        $row = fn (string $limits) => DB::table('plans')->insertGetId(['business_group' => 'company', 'name' => uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => $limits, 'feature_flags' => '[]', 'trial_days' => 0, 'is_active' => 1]);
        [$old, $set] = [$row('{"branches":2}'), $row('{"tool:deliverables":50}')];
        CompanyPlanRows::limit('tool:deliverables', 10);

        $limits = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('limits'), true);
        $this->assertEquals(['branches' => 2, 'tool:deliverables' => 10], $limits($old));
        $this->assertSame(['tool:deliverables' => 50], $limits($set));
    }
}
