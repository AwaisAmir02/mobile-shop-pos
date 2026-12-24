<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\BirthsDeaths;
use App\Actions\EmergencyArrivals;
use App\Actions\HospitalSetup;
use App\Actions\MedicoLegalCases;
use App\Actions\Patients;
use App\Enums\AuditSubject;
use App\Enums\DischargeType;
use App\Enums\EmergencyOutcome;
use App\Enums\ShopScreen;
use App\Enums\TriagePriority;
use App\Models\Bed;
use App\Models\ClinicalAmendment;
use App\Models\EmergencyArrival;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * A hospital's registers: the emergency room's arrivals with triage and what
 * happened next, medico-legal cases, and births and deaths with their
 * printouts. A register line is corrected by an amendment that keeps what it
 * said. Fixture time: 10 Nov 2026, 08:00 UTC (1 pm in Pakistan).
 */
class HospitalRegistersTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected Bed $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $ward = HospitalSetup::saveWard($this->shop->id, 'Emergency ward', null);
        $this->bed = HospitalSetup::addRoom($ward, 'Bay', 2000, 2)->beds()->orderBy('id')->first();
    }

    public function test_an_er_arrival_is_triaged_taken_and_closes_itself_when_admitted(): void
    {
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'rescue', 'brought_by' => 'Rescue 1122', 'complaint' => 'Chest pain'], $this->owner);
        $this->assertSame('ER-000001', $arrival->er_no);
        $this->assertNotSame('Chest pain', DB::table('emergency_arrivals')->value('complaint'));
        $this->assertRefused(fn () => EmergencyArrivals::log($this->asad, ['arrival_mode' => 'walk_in'], $this->owner), 'already in the ER');

        EmergencyArrivals::triage($arrival, TriagePriority::Orange, $this->owner);
        $this->travel(15)->minutes();
        $this->assertTrue($arrival->fresh()->isOverdue());
        EmergencyArrivals::see($arrival->fresh(), $this->ayesha->employee_id, $this->owner);
        $this->assertFalse($arrival->fresh()->isOverdue());

        $this->assertRefused(fn () => EmergencyArrivals::close($arrival->fresh(), EmergencyOutcome::Admitted, null, $this->owner), 'bed board');
        $admission = Admissions::admit($this->asad, $this->bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner);
        $this->assertSame([EmergencyOutcome::Admitted, $admission->id], [$arrival->fresh()->outcome, $arrival->fresh()->admission_id]);
        $this->assertRefused(fn () => EmergencyArrivals::triage($arrival->fresh(), TriagePriority::Red, $this->owner), 'left the ER');

        $second = EmergencyArrivals::log($this->bilal, ['arrival_mode' => 'walk_in'], $this->owner);
        $this->assertRefused(fn () => EmergencyArrivals::close($second, EmergencyOutcome::Referred, ' ', $this->owner), 'where they were referred');
        EmergencyArrivals::close($second, EmergencyOutcome::Referred, 'Children\'s Hospital', $this->owner);
        $this->assertSame('ER-000002', $second->er_no);
    }

    public function test_the_er_doctor_counts_the_patient_as_their_own(): void
    {
        $doctor = $this->staffUser([ShopScreen::HealthClinical], true, $this->ayesha->employee_id);
        $this->assertFalse(PatientScope::allows($doctor, $this->bilal));

        $arrival = EmergencyArrivals::log($this->bilal, ['arrival_mode' => 'walk_in'], $this->owner);
        EmergencyArrivals::see($arrival, $this->ayesha->employee_id, $this->owner);
        $this->assertTrue(PatientScope::allows($doctor, $this->bilal));
    }

    public function test_an_mlc_is_raised_once_filled_in_later_and_changed_only_by_amendment(): void
    {
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'police'], $this->owner);
        $this->assertRefused(fn () => MedicoLegalCases::open($this->asad, ['case_type' => 'assault'], null, null, $this->owner), 'ER arrival or the admission');
        $this->assertRefused(fn () => MedicoLegalCases::open($this->bilal, ['case_type' => 'assault'], $arrival, null, $this->owner), 'another patient');

        $case = MedicoLegalCases::open($this->asad, ['case_type' => 'firearm', 'findings' => 'Entry wound left thigh'], $arrival, null, $this->owner);
        $this->assertSame('MLC-000001', $case->mlc_no);
        $this->assertNotSame('Entry wound left thigh', DB::table('medico_legal_cases')->value('findings'));

        // Admitted from the ER, the admission carries the same case, so it can't be raised twice.
        $admission = Admissions::admit($this->asad, $this->bed->id, null, null, null, null, 0, null, null, $this->owner);
        $this->assertSame($case->id, MedicoLegalCases::for($admission)?->id);
        $this->assertRefused(fn () => MedicoLegalCases::open($this->asad, ['case_type' => 'firearm'], null, $admission, $this->owner), 'MLC-000001');

        // The police come later: filling the blanks needs no reason.
        $fields = ['case_type' => 'firearm', 'findings' => 'Entry wound left thigh', 'police_station' => 'Thana Gulberg', 'officer_name' => 'Aslam',
            'officer_rank' => 'ASI', 'police_informed_at' => '2026-11-10 12:30', 'docket_no' => '512/26'];
        $this->assertSame(5, MedicoLegalCases::correct($case->fresh(), $fields, null, $this->owner));
        $this->assertSame(0, ClinicalAmendment::count());

        // Changing what was written does, and keeps the earlier value.
        $this->assertRefused(fn () => MedicoLegalCases::correct($case->fresh(), ['police_station' => 'Thana Model Town'] + $fields, '', $this->owner), 'police station');
        MedicoLegalCases::correct($case->fresh(), ['police_station' => 'Thana Model Town'] + $fields, 'Wrong thana written', $this->owner);
        $amendment = ClinicalAmendment::sole();
        $this->assertSame([AuditSubject::MedicoLegalCase, 'Thana Gulberg', 'Thana Model Town'], [$amendment->subject_type, $amendment->before, $amendment->after]);
        $this->assertThrows(fn () => $case->fresh()->forceFill(['officer_name' => 'X'])->save(), LogicException::class);
    }

    public function test_births_and_deaths_go_on_their_registers_and_print(): void
    {
        $mother = Patients::register($this->shop->id, ['name' => 'Sana Asad', 'gender' => 'female', 'relation' => 'Wife'], ['customer_id' => $this->asad->customer_id]);
        $admission = Admissions::admit($mother, $this->bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner, now()->subHours(3));

        $this->assertRefused(fn () => BirthsDeaths::birth($admission, ['born_at' => '2026-11-10 09:00', 'delivery' => 'normal', 'outcome' => 'live'], $this->owner), 'before the mother');
        $birth = BirthsDeaths::birth($admission, ['born_at' => '2026-11-10 12:40', 'gender' => 'female', 'weight_grams' => '3100', 'delivery' => 'caesarean',
            'outcome' => 'live', 'father_name' => 'Asad Ali', 'employee_id' => $this->ayesha->employee_id], $this->owner);
        $twin = BirthsDeaths::birth($admission, ['born_at' => '2026-11-10 12:42', 'gender' => 'male', 'delivery' => 'caesarean', 'outcome' => 'live'], $this->owner);
        $this->assertSame(['BR-000001', 'BR-000002'], [$birth->record_no, $twin->record_no]);
        $this->get(route('health.print', ['kind' => 'birth', 'id' => $birth->id]))->assertOk();

        $this->assertRefused(fn () => BirthsDeaths::death($this->asad, ['died_at' => '2026-11-10 12:00'], null, null, $this->owner), 'certifies');
        $this->assertRefused(fn () => BirthsDeaths::death($this->asad, ['died_at' => '2026-11-10 12:00', 'employee_id' => $this->ayesha->employee_id, 'icd_code' => 'ZZZ'],
            null, null, $this->owner), 'ICD-10');
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'rescue'], $this->owner);
        EmergencyArrivals::close($arrival, EmergencyOutcome::BroughtDead, null, $this->owner);
        $death = BirthsDeaths::death($this->asad, ['died_at' => '2026-11-10 12:50', 'employee_id' => $this->ayesha->employee_id, 'cause' => 'Cardiac arrest',
            'icd_code' => 'i46.9', 'next_of_kin' => 'Bilal Asad', 'kin_relation' => 'Son', 'kin_cnic' => '3520212345671'], null, $arrival, $this->owner);
        $this->assertSame(['DR-000001', 'I46.9', '35202-1234567-1'], [$death->record_no, $death->icd_code, $death->kin_cnic]);
        $this->assertNotSame('Cardiac arrest', DB::table('death_records')->value('cause'));
        $this->assertRefused(fn () => BirthsDeaths::death($this->asad, ['died_at' => '2026-11-10 12:50', 'employee_id' => $this->ayesha->employee_id], null, null, $this->owner),
            'already on the register');

        // A corrected time of death is an amendment, even on the same day.
        BirthsDeaths::correctDeath($death->fresh(), ['died_at' => '2026-11-10 12:35', 'employee_id' => $this->ayesha->employee_id, 'cause' => 'Cardiac arrest',
            'icd_code' => 'I46.9', 'next_of_kin' => 'Bilal Asad', 'kin_relation' => 'Son', 'kin_cnic' => '35202-1234567-1'], 'Time read from the monitor', $this->owner);
        $this->assertEquals(Carbon::parse('2026-11-10 07:35', 'UTC'), $death->fresh()->died_at);
        $this->assertSame(1, ClinicalAmendment::where('subject_type', AuditSubject::DeathRecord->value)->count());
        $this->get(route('health.print', ['kind' => 'death', 'id' => $death->id]))->assertOk();
    }

    public function test_a_death_in_a_ward_shows_on_the_admission_for_the_desk_to_discharge(): void
    {
        $admission = Admissions::admit($this->asad, $this->bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner, now()->subHours(3));
        $this->assertRefused(fn () => BirthsDeaths::birth($admission, ['born_at' => '2026-11-10 12:00', 'delivery' => 'normal', 'outcome' => 'live'], $this->owner),
            'mother');
        $death = BirthsDeaths::death($this->asad, ['died_at' => '2026-11-10 12:45', 'employee_id' => $this->ayesha->employee_id], $admission, null, $this->owner);

        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk);
        Livewire::test('admissions.show', ['admission' => $admission])->assertSee('data-death-recorded', false)
            ->call('openDischarge')->assertSet('dischargeType', DischargeType::Expired->value)->assertSet('dischargeAt', '2026-11-10T12:45');

        // The registers and their printouts are clinical.
        $this->get(route('health.print', ['kind' => 'death', 'id' => $death->id]))->assertForbidden();
        $this->get(route('births-deaths.index'))->assertForbidden();
        $this->get(route('emergency.mlc'))->assertForbidden();
    }

    public function test_the_er_screen_hides_the_complaint_from_the_desk_and_the_registers_list_their_lines(): void
    {
        EmergencyArrivals::log($this->asad, ['arrival_mode' => 'walk_in', 'triage' => 'red', 'complaint' => 'Snake bite'], $this->owner);

        $this->get(route('emergency.index'))->assertOk()->assertSee('Snake bite')->assertSee('data-triage="red"', false);
        Livewire::test('emergency.index')->call('openLog')->set('newPatient.name', 'Unknown male')->set('arrival.arrival_mode', 'police')->call('log')->assertHasNoErrors();
        $this->assertSame(2, EmergencyArrival::count());
        $this->assertSame('Unknown male', EmergencyArrival::latest('id')->first()->patient->name);

        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk);
        $this->get(route('emergency.index'))->assertOk()->assertSee('Asad Ali')->assertDontSee('Snake bite')->assertDontSee('data-set-triage', false);

        $this->actingAs($this->owner);
        $case = MedicoLegalCases::open($this->asad, ['case_type' => 'animal_bite'], EmergencyArrival::first(), null, $this->owner);
        $this->get(route('emergency.mlc'))->assertOk()->assertSee($case->mlc_no)->assertSee('Not yet told');
        $this->get(route('births-deaths.index', ['tab' => 'deaths']))->assertOk()->assertSee('No deaths this month');
    }

    protected function assertRefused(callable $attempt, string $message): void
    {
        try {
            $attempt();
            $this->fail('It should have been refused: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsStringIgnoringCase($message, collect($e->errors())->flatten()->implode(' '));
        }
    }
}
