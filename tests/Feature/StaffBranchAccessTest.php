<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Consignment;
use App\Models\Role;
use App\Models\Shop;
use App\Models\User;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Which branches a staff member sees is what they were given on the Team screen: all, some, or none (owner, 2026-12-21). */
class StaffBranchAccessTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    /** One parcel at each branch. */
    private function network(): void
    {
        $this->setUpNetwork();
        $this->book();

        foreach (['Multani' => $this->multan, 'Karachiite' => $this->karachi] as $name => $branch) {
            $parcel = $this->book(['receiver_name' => $name]);
            Consignment::withoutGlobalScopes()->whereKey($parcel->id)->update(['branch_id' => $branch->id, 'current_branch_id' => $branch->id, 'destination_branch_id' => $branch->id]);
        }
    }

    /** @param  list<int>|null  $ids */
    private function staffSeeing(?array $ids, array $permissions = ['parcels', 'cod-cash', 'users']): User
    {
        $user = $this->branchStaff($this->lahore, $permissions);
        $user->update(User::branchAttributes($ids));

        return $user->fresh();
    }

    /** @return list<string> */
    private function receivers(): array
    {
        return Consignment::query()->orderBy('id')->pluck('receiver_name')->all();
    }

    public function test_working_at_main_shows_only_mains_parcels_until_every_branch_is_given(): void
    {
        $this->network();
        $this->actingAs($this->staffSeeing([$this->lahore->id]));
        $this->assertSame(['Ayesha Khan'], $this->receivers());
        $this->assertFalse(CourierNetwork::atHeadOffice($this->shop->id));
        $this->get(route('parcels.index'))->assertOk()->assertDontSee('Multani');
        Volt::test('cod.index')->assertDontSee("show('shippers')", false)->assertDontSee("show('payouts')", false);

        $this->actingAs($this->staffSeeing(null));
        $this->assertCount(3, $this->receivers());
        $this->assertTrue(CourierNetwork::atHeadOffice($this->shop->id));
        Volt::test('cod.index')->assertSee("show('shippers')", false);

        // Looking at Main in the switcher narrows like any branch, and head office keeps its money screens.
        $this->workingAt($this->lahore);
        $this->assertSame(['Ayesha Khan'], $this->receivers());
        Volt::test('cod.index')->assertSee("show('shippers')", false);
    }

    public function test_someone_with_several_branches_works_in_one_at_a_time_and_never_reaches_another(): void
    {
        $this->network();
        $this->actingAs($this->staffSeeing([$this->multan->id, $this->karachi->id]));
        $context = BranchContext::current();
        $this->assertSame([['Multani'], $this->multan->id], [$this->receivers(), $context->recordingBranchId()]);

        $this->get(route('parcels.index'))->assertOk()->assertSee('branchSwitcher')->assertDontSee('All branches');
        Volt::test('layout.branch-switcher')->set('branchId', (string) $this->karachi->id)->assertRedirect();
        $this->assertSame([['Karachiite'], $this->karachi->id], [$this->receivers(), $context->recordingBranchId()]);
        Volt::test('layout.branch-switcher')->set('branchId', (string) $this->lahore->id)->assertForbidden();
        Volt::test('layout.branch-switcher')->set('branchId', '')->assertForbidden();

        // A branch forced into the session, or into a report, is still not theirs.
        $this->workingAt($this->lahore);
        $this->assertSame(['Multani'], $this->receivers());
        $this->assertSame(['Multani'], $context->forBranch($this->lahore->id, fn () => $this->receivers()));

        // The one they start at closes: the other is still theirs.
        $this->multan->update(['archived_at' => now()]);
        $this->assertSame($this->karachi->id, $context->restrictedBranchId());
    }

    public function test_someone_with_no_branch_sees_nothing_until_given_one(): void
    {
        $this->network();
        $user = $this->staffSeeing([], ['parcels', 'sales', 'customers', 'dashboard', 'reports']);
        $this->actingAs($user);
        $this->assertTrue($user->hasNoBranch());
        $this->assertSame([], $this->receivers());

        foreach (['dashboard', 'parcels.index', 'customers.index', 'welcome', 'support.index', 'reports.index'] as $route) {
            $this->get(route($route))->assertRedirect(route('no-branch'));
        }

        $this->getJson(route('customers.index'))->assertForbidden();
        $this->get(route('no-branch'))->assertOk()->assertSee('data-no-branch', false)->assertDontSee('Ali Traders');
        $this->get(route('profile'))->assertOk()->assertSee('No branch yet')->assertDontSee('Ali Traders');

        try {
            BranchContext::current()->recordingBranchId();
            $this->fail('Nothing can be recorded without a branch.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $user->update(User::branchAttributes([$this->multan->id]));
        $this->actingAs($user->fresh());
        $this->get(route('parcels.index'))->assertOk()->assertSee('Multani');
        Volt::test('no-branch.index')->assertRedirect('/');
    }

    public function test_the_owner_chooses_all_some_or_none_on_the_team_screen(): void
    {
        $this->setUpNetwork();
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['parcels']]);
        // In a network nobody gets a branch by accident.
        Volt::test('users.index')->call('openCreate')->assertSet('branchId', 'none')->assertSee('data-no-branch-note', false)
            ->set('roleId', $role->id)->set('name', 'Nasir')->set('email', 'nasir@example.com')->call('save')->assertHasNoErrors();
        $nasir = User::where('name', 'Nasir')->sole();
        $this->assertSame([], $nasir->allowedBranchIds());
        Volt::test('users.index')->assertSeeInOrder(['All branches', 'No branch yet'])->assertDontSee('@else');

        $edit = fn () => Volt::test('users.index')->call('openEdit', $nasir->id);
        $edit()->assertSet('branchId', 'none')->set('branchId', 'several')->set('branchIds', [])->call('save')->assertHasErrors('branchId')
            ->set('branchIds', [(string) $this->karachi->id, (string) $this->multan->id])->call('save')->assertHasNoErrors();
        $this->assertSame([$this->karachi->id, $this->multan->id], $nasir->fresh()->allowedBranchIds());
        Volt::test('users.index')->assertSee('Karachi, Multan');

        // Where they start stays where it was, whichever way round they are ticked.
        $edit()->assertSet('branchId', 'several')->set('branchIds', [(string) $this->lahore->id, (string) $this->karachi->id])->call('save')->assertHasNoErrors();
        $this->assertSame([$this->karachi->id, $this->lahore->id], $nasir->fresh()->allowedBranchIds());

        $edit()->set('branchId', (string) $this->multan->id)->call('save')->assertHasNoErrors();
        $this->assertSame([[$this->multan->id], null], [$nasir->fresh()->allowedBranchIds(), $nasir->fresh()->branch_ids]);
        $edit()->set('branchId', '')->call('save')->assertHasNoErrors();
        $this->assertNull($nasir->fresh()->allowedBranchIds());

        $theirs = Branch::withoutGlobalScopes()->firstOrCreate(['shop_id' => Shop::create(['name' => 'Other'])->id, 'is_main' => true], ['name' => 'Main']);
        $edit()->set('branchId', (string) $theirs->id)->call('save')->assertHasErrors('branchId');
        $edit()->set('branchId', 'several')->set('branchIds', [(string) $theirs->id])->call('save')->assertHasErrors('branchId');
        $this->assertNull($this->owner->fresh()->allowedBranchIds());
    }

    public function test_nobody_can_give_a_branch_they_cannot_see_to_anyone_or_themselves(): void
    {
        $this->setUpNetwork();
        $manager = $this->staffSeeing([$this->multan->id]);
        $everywhere = $this->staffSeeing(null);
        $this->actingAs($manager);
        $edit = fn (User $user) => Volt::test('users.index')->call('openEdit', $user->id);

        foreach (['', (string) $this->lahore->id] as $wider) {
            $edit($manager)->set('branchId', $wider)->call('save')->assertHasErrors('branchId');
        }

        $edit($manager)->set('branchId', 'several')->set('branchIds', [(string) $this->multan->id, (string) $this->karachi->id])->call('save')->assertHasErrors('branchId');
        Volt::test('users.index')->call('openCreate')->set('name', 'Wide')->set('email', 'wide@example.com')->set('roleId', $manager->role_id)->set('branchId', '')->call('save')->assertHasErrors('branchId');
        $this->assertSame([$this->multan->id], $manager->fresh()->allowedBranchIds());

        // Anything else about someone who has more than they do can still be changed.
        $edit($everywhere)->set('name', 'Renamed')->call('save')->assertHasNoErrors();
        $this->assertSame(['Renamed', null], [$everywhere->fresh()->name, $everywhere->fresh()->allowedBranchIds()]);
    }

    public function test_a_branch_someone_sees_among_others_cannot_be_archived(): void
    {
        $this->setUpNetwork();
        $this->staffSeeing([$this->multan->id, $this->karachi->id]);
        Volt::test('branches.index')->call('archive', $this->karachi->id);
        $this->assertNull($this->karachi->fresh()->archived_at);
    }
}
