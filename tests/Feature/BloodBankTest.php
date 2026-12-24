<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\BloodBank;
use App\Actions\BloodDonors;
use App\Actions\BloodStock;
use App\Actions\HospitalSetup;
use App\Enums\AuditSubject;
use App\Enums\BloodComponent;
use App\Enums\BloodGroup;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodUnitStatus;
use App\Enums\CrossmatchResult;
use App\Enums\HealthTool;
use App\Enums\ScreeningResult;
use App\Enums\ShopScreen;
use App\Enums\TtiMarker;
use App\Models\AccessLog;
use App\Models\BloodDonor;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\TransfusionReaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * A hospital blood bank: donors and their checks, the bag's grouping and
 * infection screening, the patient's request, cross-match, issue with its
 * slip, the unit coming back, and transfusion reactions. Hospital-only and
 * clinical-only. Fixture time: 10 Nov 2026, 08:00 UTC (1 pm in Pakistan).
 */
class BloodBankTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    /** Checks that pass. */
    private const FIT = ['kind' => 'voluntary', 'weight_kg' => '70', 'hb' => '14', 'bp_systolic' => '120', 'bp_diastolic' => '80', 'pulse' => '72',
        'volume_ml' => '450'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
    }

    public function test_a_fit_donor_gives_and_the_units_wait_in_quarantine_until_grouped_and_screened(): void
    {
        $donor = $this->donor();
        $this->assertSame('BD-000001', $donor->donor_no);
        $this->assertNotSame('35202-1234567-1', DB::table('blood_donors')->value('cnic'));

        $this->expectRefusal(fn () => BloodDonors::collect($donor, ['hb' => '11'] + self::FIT, [BloodComponent::WholeBlood], $this->owner), 'Haemoglobin');
        $donation = BloodDonors::collect($donor, self::FIT, [BloodComponent::PackedCells, BloodComponent::Ffp], $this->owner);
        $this->assertSame(['DN-000001-PRC', 'DN-000001-FFP'], BloodUnit::orderBy('id')->pluck('unit_no')->all());
        $this->assertSame([BloodUnitStatus::Quarantine], BloodUnit::all()->pluck('status')->unique()->values()->all());
        $this->assertEquals(now()->addDays(35)->toDateString(), BloodUnit::where('component', 'packed_cells')->first()->expires_at->toDateString());

        $this->expectRefusal(fn () => BloodDonors::screen($donation, $this->results(), $this->owner), 'Group the bag first');
        $this->expectRefusal(fn () => BloodDonors::group($donation, BloodGroup::APos, $this->owner), 'record says B+');
        BloodDonors::group($donation, BloodGroup::BPos, $this->owner);
        $this->assertSame([BloodGroup::BPos], BloodUnit::all()->pluck('blood_group')->unique()->values()->all());

        BloodDonors::screen($donation->fresh(), $this->results(), $this->owner);
        $this->assertSame(ScreeningResult::NonReactive, $donation->fresh()->screening);
        $this->assertSame(2, BloodUnit::where('status', 'available')->count());

        // Too soon to give again.
        $this->assertStringContainsString('Last gave', (string) BloodDonors::ineligibility($donor, now()->addDays(30)));
        $this->assertNull(BloodDonors::ineligibility($donor, now()->addDays(91)));
    }

    public function test_a_reactive_screen_throws_the_units_away_and_defers_the_donor_for_good(): void
    {
        $donor = $this->donor();
        $donation = BloodDonors::collect($donor, self::FIT, [BloodComponent::WholeBlood], $this->owner);
        BloodDonors::group($donation, BloodGroup::BPos, $this->owner);
        BloodDonors::screen($donation->fresh(), [TtiMarker::HepatitisC->value => 'reactive'] + $this->results(), $this->owner);

        $this->assertSame(BloodUnitStatus::Discarded, BloodUnit::sole()->status);
        $this->assertTrue($donor->fresh()->deferred_permanently);
        $this->assertNotNull(BloodDonors::ineligibility($donor->fresh(), now()->addYears(2)));
        $this->assertStringNotContainsString('reactive', (string) DB::table('blood_donations')->value('tti_results'), 'Results are encrypted');
    }

    public function test_red_cells_go_out_only_after_a_compatible_cross_match_and_carry_the_charge(): void
    {
        HospitalSetup::saveCharges($this->shop, null, ['packed_cells' => '1500']);
        $unit = $this->receive('PRC-1', BloodGroup::OPos);
        $wrong = $this->receive('PRC-2', BloodGroup::APos);
        $request = $this->request(['urgency' => 'routine']);

        $this->expectRefusal(fn () => BloodBank::crossmatch($request, $unit, CrossmatchResult::Compatible, null, $this->owner), 'Group the patient');
        BloodBank::groupPatient($request, BloodGroup::OPos, $this->owner);
        $this->expectRefusal(fn () => BloodBank::crossmatch($request->fresh(), $wrong, CrossmatchResult::Compatible, null, $this->owner), "doesn't suit");
        $this->expectRefusal(fn () => BloodBank::issue($request->fresh(), $unit, 'Nurse Sana', $this->owner), 'Cross-match the unit first');

        BloodBank::crossmatch($request->fresh(), $unit, CrossmatchResult::Compatible, 'IAT', $this->owner);
        $this->assertSame([BloodUnitStatus::Reserved, $request->id], [$unit->fresh()->status, $unit->fresh()->reserved_request_id]);
        $this->assertSame('PRC-1', BloodStock::candidates($request->fresh())->first()->unit_no, 'The held unit comes first');

        $issue = BloodBank::issue($request->fresh(), $unit->fresh(), 'Nurse Sana', $this->owner);
        $this->assertSame(BloodUnitStatus::Issued, $unit->fresh()->status);
        $this->assertSame(BloodRequestStatus::Done, $request->fresh()->status, 'One unit asked for, one gone out');
        $this->assertSame(1500.0, (float) Sale::findOrFail($issue->sale_id)->total);

        $this->get(route('health.print', ['kind' => 'blood', 'id' => $issue->id]))->assertOk();
    }

    public function test_an_emergency_goes_out_before_the_cross_match_on_a_doctors_word_and_an_ungrouped_patient_gets_o_negative(): void
    {
        $oPos = $this->receive('PRC-1', BloodGroup::OPos);
        $oNeg = $this->receive('PRC-2', BloodGroup::ONeg);
        $request = $this->request(['urgency' => 'emergency']);

        $this->expectRefusal(fn () => BloodBank::issue($request, $oNeg, 'Nurse Sana', $this->owner), 'Cross-match the unit first');
        $this->expectRefusal(fn () => BloodBank::issue($request, $oPos, 'Nurse Sana', $this->owner, $this->ayesha->employee_id), 'ungrouped patient');

        $issue = BloodBank::issue($request, $oNeg, 'Nurse Sana', $this->owner, $this->ayesha->employee_id);
        $this->assertSame($this->ayesha->employee_id, $issue->released_by_employee_id);
        $this->assertNull($issue->sale_id, 'No fee set: nothing billed');
    }

    public function test_an_admitted_patients_charge_goes_on_the_running_bill_and_a_returned_unit_cancels_it(): void
    {
        HospitalSetup::saveCharges($this->shop, null, ['ffp' => '900']);
        $ward = HospitalSetup::saveWard($this->shop->id, 'Medical', null);
        $bed = HospitalSetup::addRoom($ward, 'General', 3000, 1)->beds()->first();
        $admission = Admissions::admit($this->asad, $bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner);

        $unit = $this->receive('FFP-1', BloodGroup::AbPos, BloodComponent::Ffp);
        $request = $this->request(['component' => 'ffp', 'units' => '2', 'patient_group' => 'o_pos']);
        $this->assertSame($admission->id, $request->admission_id);

        $issue = BloodBank::issue($request, $unit, 'Nurse Sana', $this->owner);
        $this->assertSame($admission->id, Sale::findOrFail($issue->sale_id)->admission_id);
        $this->assertTrue($request->fresh()->isOpen(), 'One of two units out');

        $this->travel(20)->minutes();
        BloodBank::returnUnit($issue, 'Not needed', $this->owner);
        $this->assertSame(BloodUnitStatus::Available, $unit->fresh()->status);
        $this->assertTrue(Sale::withoutGlobalScopes()->findOrFail($issue->getOriginal('sale_id'))->isCancelled());
        $this->expectRefusal(fn () => BloodBank::returnUnit($issue->fresh(), 'Again', $this->owner), 'already come back');
    }

    public function test_a_unit_back_after_half_an_hour_is_thrown_away(): void
    {
        $unit = $this->receive('FFP-1', BloodGroup::AbPos, BloodComponent::Ffp);
        $issue = BloodBank::issue($this->request(['component' => 'ffp', 'patient_group' => 'a_pos']), $unit, 'Nurse Sana', $this->owner);

        $this->travel(45)->minutes();
        BloodBank::returnUnit($issue, 'Patient moved', $this->owner);
        $this->assertSame(BloodUnitStatus::Discarded, $unit->fresh()->status);
    }

    public function test_a_reaction_is_reported_once_kept_encrypted_and_never_edited(): void
    {
        $unit = $this->receive('PLT-1', BloodGroup::APos, BloodComponent::Platelets);
        $issue = BloodBank::issue($this->request(['component' => 'platelets', 'patient_group' => 'a_pos']), $unit, 'Nurse Sana', $this->owner);
        $this->travel(20)->minutes();
        $this->passSecondStep($this->owner);
        BloodBank::transfusion($issue, '2026-11-10 13:05', null, $this->owner);
        $this->expectRefusal(fn () => BloodBank::returnUnit($issue->fresh(), 'x', $this->owner), 'transfusion has started');
        $reaction = BloodBank::reportReaction($issue->fresh(), ['noticed_at' => '2026-11-10 13:15', 'kind' => 'febrile', 'severity' => 'mild',
            'details' => 'Temp 38.6', 'action_taken' => 'Stopped, paracetamol'], $this->owner);
        $this->assertNotSame('Temp 38.6', DB::table('transfusion_reactions')->value('details'));
        $this->assertThrows(fn () => $reaction->forceFill(['severity' => 'severe'])->save(), LogicException::class);
        $this->assertThrows(fn () => TransfusionReaction::sole()->delete(), LogicException::class);

        $logged = AccessLog::query()->pluck('detail')->implode(' ');
        $this->assertStringNotContainsString('Temp', $logged, 'The access log the desk can see names no findings');
    }

    public function test_closing_a_request_puts_held_units_back(): void
    {
        $unit = $this->receive('PRC-1', BloodGroup::OPos);
        $request = $this->request(['patient_group' => 'o_pos']);
        BloodBank::crossmatch($request, $unit, CrossmatchResult::Compatible, null, $this->owner);

        BloodBank::cancel($request->fresh(), $this->owner);
        $this->assertSame([BloodRequestStatus::Cancelled, BloodUnitStatus::Available], [$request->fresh()->status, $unit->fresh()->status]);
    }

    public function test_expired_units_are_thrown_away_and_never_issued(): void
    {
        $unit = $this->receive('PLT-1', BloodGroup::APos, BloodComponent::Platelets, '2026-11-11');
        $request = $this->request(['component' => 'platelets', 'patient_group' => 'a_pos']);

        $this->travel(2)->days();
        $this->passSecondStep($this->owner);
        $this->expectRefusal(fn () => BloodBank::issue($request, $unit, 'Nurse Sana', $this->owner), 'in date');
        $this->assertSame(1, BloodStock::discardExpired($this->shop->id, $this->owner));
        $this->assertSame(BloodUnitStatus::Discarded, $unit->fresh()->status);
    }

    public function test_the_screens_are_for_clinical_staff_in_a_hospital(): void
    {
        $request = $this->request([]);
        $unit = $this->receive('PRC-1', BloodGroup::OPos);
        BloodDonors::collect($this->donor(), self::FIT, [BloodComponent::WholeBlood], $this->owner);

        foreach (['blood-bank.index', 'blood-bank.requests', 'blood-bank.donations', 'blood-bank.donors'] as $route) {
            $this->get(route($route))->assertOk();
        }

        $this->get(route('blood-bank.request', $request))->assertOk()->assertSee($unit->unit_no);
        $this->assertSame(1, AccessLog::query()->where('subject_type', AuditSubject::BloodRequest->value)->where('action', 'viewed')->count());

        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk)->get(route('blood-bank.index'))->assertForbidden();

        $clinic = Shop::create(['name' => 'Small clinic', 'business_category' => 'clinic', 'phone' => '0421112224']);
        $this->assertFalse($clinic->usesTool(HealthTool::BloodBank));
    }

    public function test_the_donor_and_donation_screens_register_take_group_and_screen(): void
    {
        Livewire::test('blood-bank.donors')->call('openForm')
            ->set('form.name', 'Kamran Shah')->set('form.gender', 'male')->set('form.date_of_birth', '1995-05-01')->set('form.blood_group', 'o_neg')
            ->call('save')->assertHasNoErrors();
        $donor = BloodDonor::sole();

        Livewire::test('blood-bank.donations', ['forDonor' => $donor->id])->assertSet('donorId', $donor->id)
            ->set('form.weight_kg', '72')->set('form.hb', '14.2')->set('form.bp_systolic', '118')->set('form.bp_diastolic', '76')->set('form.pulse', '70')
            ->call('collect')->assertHasNoErrors();

        $donation = $donor->donations()->sole();
        Livewire::test('blood-bank.donations')->call('openTest', $donation->id, 'bb-group')->set('group', 'o_neg')->call('saveGroup')->assertHasNoErrors()
            ->call('openTest', $donation->id, 'bb-screen')->call('saveScreen')->assertHasErrors('results.hbsag')
            ->set('results', $this->results())->call('saveScreen')->assertHasNoErrors();
        $this->assertSame(BloodUnitStatus::Available, BloodUnit::sole()->status);

        Livewire::test('blood-bank.donors')->call('openDefer', $donor->id)->set('deferUntil', '2027-01-01')->set('deferReason', 'Recent tattoo')
            ->call('defer')->assertHasNoErrors()->assertSee('Cannot give');
    }

    protected function donor(): BloodDonor
    {
        return BloodDonors::save($this->shop->id, ['name' => 'Kamran Shah', 'cnic' => '3520212345671', 'gender' => 'male', 'date_of_birth' => '1990-01-01',
            'blood_group' => 'b_pos'], $this->owner);
    }

    /** @return array<string, string> every marker non-reactive */
    protected function results(): array
    {
        return collect(TtiMarker::cases())->mapWithKeys(fn ($m) => [$m->value => 'non_reactive'])->all();
    }

    protected function receive(string $no, BloodGroup $group, BloodComponent $component = BloodComponent::PackedCells, string $expires = '2026-12-01'): BloodUnit
    {
        return BloodStock::receive($this->shop->id, ['unit_no' => $no, 'component' => $component->value, 'blood_group' => $group->value,
            'expires_at' => $expires, 'received_from' => 'Regional Blood Centre'], $this->owner);
    }

    /** @param  array<string, string>  $fields */
    protected function request(array $fields): BloodRequest
    {
        return BloodBank::request($this->asad, $fields + ['component' => 'packed_cells', 'units' => '1', 'urgency' => 'routine',
            'employee_id' => (string) $this->ayesha->employee_id], $this->owner);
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
