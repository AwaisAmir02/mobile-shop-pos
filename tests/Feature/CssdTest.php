<?php

namespace Tests\Feature;

use App\Actions\HospitalSetup;
use App\Actions\SterileSupply;
use App\Enums\CycleResult;
use App\Enums\ShopScreen;
use App\Enums\SterilizationMethod;
use App\Models\SterilePack;
use App\Models\SterileSet;
use App\Models\SterilizationCycle;
use App\Models\Ward;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * The sterile supply department: a set goes through a sterilizer load, the
 * load is checked, and its pack goes to one ward or theatre and comes back.
 * Fixture time: 10 Nov 2026, 08:00 UTC (1 pm in Pakistan).
 */
class CssdTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected SterileSet $set;

    protected Ward $ward;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $this->set = SterileSupply::saveSet($this->shop->id, ['code' => 'LAP-01', 'name' => 'Laparotomy set', 'contents' => '42 pieces', 'shelf_days' => 30]);
        $this->ward = HospitalSetup::saveWard($this->shop->id, 'Surgical', null);
    }

    public function test_a_set_is_sterilized_checked_sent_and_comes_back(): void
    {
        $cycle = $this->load();
        $this->assertSame('ST-000001', $cycle->cycle_no);
        $pack = SterilePack::sole();
        $this->assertSame('2026-12-10', $pack->sterile_until->toDateString());

        $this->expectRefusal(fn () => SterileSupply::issue($pack, $this->ward->id, null, null, $this->owner), 'passed its check');
        $this->expectRefusal(fn () => SterileSupply::check($cycle, CycleResult::Failed, '', $this->owner), 'what failed');
        SterileSupply::check($cycle, CycleResult::Passed, null, $this->owner);
        $this->expectRefusal(fn () => SterileSupply::check($cycle->fresh(), CycleResult::Failed, 'x', $this->owner), 'been checked');

        $this->expectRefusal(fn () => SterileSupply::issue($pack->fresh(), $this->ward->id, null, 'OT 2', $this->owner), 'one ward');
        SterileSupply::issue($pack->fresh(), $this->ward->id, null, null, $this->owner);
        $this->assertSame('Surgical', $pack->fresh()->destination());
        $this->expectRefusal(fn () => SterileSupply::issue($pack->fresh(), $this->ward->id, null, null, $this->owner), 'already gone out');
        $this->expectRefusal(fn () => $this->load(), 'Still out');

        SterileSupply::returned($pack->fresh());
        $this->expectRefusal(fn () => SterileSupply::returned($pack->fresh()), "isn't out");
        $this->assertSame('ST-000002', $this->load()->cycle_no);
    }

    public function test_a_failed_loads_pack_never_goes_out_and_a_newer_load_replaces_an_older_pack(): void
    {
        $failed = $this->load();
        SterileSupply::check($failed, CycleResult::Failed, 'Indicator did not change', $this->owner);
        $old = SterilePack::sole();
        $this->expectRefusal(fn () => SterileSupply::issue($old, $this->ward->id, null, null, $this->owner), 'passed its check');

        $passed = $this->load();
        SterileSupply::check($passed, CycleResult::Passed, null, $this->owner);
        $first = SterilePack::where('sterilization_cycle_id', $passed->id)->sole();

        $third = $this->load();
        SterileSupply::check($third, CycleResult::Passed, null, $this->owner);
        $this->expectRefusal(fn () => SterileSupply::issue($first, $this->ward->id, null, null, $this->owner), 'newer load');
    }

    public function test_a_pack_past_its_sterile_date_is_processed_again(): void
    {
        SterileSupply::check($this->load(), CycleResult::Passed, null, $this->owner);
        $this->travel(31)->days();

        $this->expectRefusal(fn () => SterileSupply::issue(SterilePack::sole(), $this->ward->id, null, null, $this->owner), 'past its sterile date');
    }

    public function test_the_screen_runs_the_whole_round_and_is_for_hospital_staff_at_the_desk(): void
    {
        Livewire::test('cssd.index')->set('show', 'sets')->call('openSet')->set('setForm.code', 'LAP-01')->set('setForm.name', 'Dup')
            ->call('saveSet')->assertHasErrors('setForm.code')
            ->call('openLoad')->set('setIds', [(string) $this->set->id])->call('runLoad')->assertHasNoErrors()
            ->set('show', 'loads')->assertSee('ST-000001')
            ->call('openCheck', SterilePack::sole()->sterilization_cycle_id)->set('result', 'passed')->call('check')->assertHasNoErrors()
            ->set('show', 'store')->assertSee('LAP-01')
            ->call('openIssue', SterilePack::sole()->id)->set('destination', 'other')->set('elsewhere', 'Labour room')->call('issue')->assertHasNoErrors()
            ->set('show', 'out')->assertSee('Labour room')
            ->call('returned', SterilePack::sole()->id)->assertSet('show', 'out');
        $this->assertNotNull(SterilePack::sole()->returned_at);

        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk)->get(route('cssd.index', ['show' => 'nonsense']))->assertOk();
        $this->actingAs($this->staffUser([ShopScreen::Sales]))->get(route('cssd.index'))->assertForbidden();
    }

    protected function load(): SterilizationCycle
    {
        return SterileSupply::runCycle($this->shop->id, SterilizationMethod::Steam, 'Autoclave 1', null, [$this->set->id], $this->owner);
    }

    protected function expectRefusal(callable $attempt, string $message): void
    {
        try {
            $attempt();
            $this->fail('It should have been refused: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsStringIgnoringCase($message, collect($e->errors())->flatten()->implode(' '));
        }
    }
}
