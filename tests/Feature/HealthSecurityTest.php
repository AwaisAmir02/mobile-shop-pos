<?php

namespace Tests\Feature;

use App\Actions\Doctors;
use App\Actions\HealthSetup;
use App\Actions\Opd;
use App\Actions\PatientPrescriptions;
use App\Actions\Visits;
use App\Enums\AccessAction;
use App\Enums\AuditSubject;
use App\Enums\ShopScreen;
use App\Models\AccessLog;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use App\Support\Totp;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/** Who opens clinical records: front desk vs clinical, own patients only, the owner's switch, two-step sign-in and the access log. */
class HealthSecurityTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic();
    }

    public function test_the_front_desk_registers_and_bills_but_never_opens_a_record(): void
    {
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);
        $rx = PatientPrescriptions::create($visit, $this->owner);
        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk);

        $this->get(route('patients.index'))->assertOk();
        $this->get(route('opd.index'))->assertOk();
        $this->get(route('patients.show', $this->asad))->assertOk()->assertDontSee('data-records', false);
        $this->get(route('visits.show', $visit))->assertForbidden();
        $this->get(route('patients.records', $this->asad))->assertForbidden();
        $this->get(route('health.print', ['kind' => 'prescription', 'id' => $rx->id]))->assertForbidden();
        $this->assertFalse(TwoFactor::requiredFor($desk), 'Only clinical users need the second step');
    }

    public function test_a_doctor_limited_to_own_patients_sees_only_theirs(): void
    {
        $imran = Doctors::save($this->shop->id, ['name' => 'Imran Shah', 'consultation_fee' => 1000]);
        $mine = Visits::start($this->asad, $imran->employee_id, null, $this->owner);
        $theirs = Visits::start($this->bilal, $this->ayesha->employee_id, null, $this->owner);
        $doctor = $this->staffUser([ShopScreen::HealthClinical], ownPatientsOnly: true, employeeId: $imran->employee_id);
        $this->actingAs($doctor);
        $this->passSecondStep($doctor);

        $this->assertTrue(PatientScope::allows($doctor, $this->asad));
        $this->assertFalse(PatientScope::allows($doctor, $this->bilal));
        $this->get(route('visits.show', $mine))->assertOk();
        // Another doctor's patient isn't there at all for him: not even that the record exists.
        $this->get(route('visits.show', $theirs))->assertNotFound();

        // Booked with him counts as his too.
        Opd::book($this->bilal, $imran->employee_id, '2026-11-11', '10:00', null, $this->owner->id);
        $this->assertTrue(PatientScope::allows($doctor, $this->bilal->fresh()));

        // A limited role with no staff record sees nobody, never everyone.
        $this->assertFalse(PatientScope::allows($this->staffUser([ShopScreen::HealthClinical], ownPatientsOnly: true), $this->asad));
    }

    public function test_a_hospital_owner_needs_the_switch_and_turning_it_on_is_logged(): void
    {
        $this->openClinic('hospital');
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);

        $this->assertFalse($this->owner->hasAccessTo(ShopScreen::HealthClinical));
        $this->get(route('visits.show', $visit))->assertForbidden();

        HealthSetup::setOwnerClinicalAccess($this->shop, true, $this->owner);
        $this->owner->shop->refresh();
        $this->assertTrue($this->owner->fresh()->hasAccessTo(ShopScreen::HealthClinical));
        $this->get(route('visits.show', $visit))->assertOk();

        $setting = AuditTrail::settings($this->shop)->first();
        $this->assertSame(AuditSubject::Setting, $setting->subject_type);
        $this->assertSame('Owner can see clinical records', $setting->detail);
    }

    public function test_a_clinical_user_must_pass_the_second_step(): void
    {
        // The RFC 6238 test secret: at 59 seconds the 6-digit code is 287082.
        $this->assertSame(1, Totp::matchingStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59));

        $doctor = $this->staffUser([ShopScreen::HealthClinical]);
        $this->flushSession();
        $this->actingAs($doctor)->get(route('opd.index'))->assertRedirect(route('two-factor'));

        $secret = TwoFactor::begin($doctor);
        $codes = TwoFactor::confirm($doctor, Totp::at($secret, intdiv(time(), 30)));
        $this->assertCount(8, $codes ?? []);
        $this->assertTrue(TwoFactor::verify($doctor->fresh(), $codes[0]), 'A recovery code works once');
        $this->assertFalse(TwoFactor::verify($doctor->fresh(), $codes[0]));

        // An idle clinical session ends.
        $this->passSecondStep($doctor);
        $this->get(route('opd.index'))->assertOk();
        $this->travel(16)->minutes();
        $this->get(route('opd.index'))->assertRedirect(route('login'));
    }

    public function test_every_view_of_a_record_is_logged_and_the_log_cannot_be_changed(): void
    {
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);

        $this->get(route('visits.show', $visit))->assertOk();
        $this->get(route('patients.records', $this->asad))->assertOk();
        $lines = AuditTrail::about($this->asad)->get();
        $this->assertGreaterThanOrEqual(2, $lines->where('action', AccessAction::Viewed)->count());
        $this->assertSame($this->owner->name, $lines->first()->actor);

        $this->get(route('patients.access-log', $this->asad))->assertOk()->assertSee($this->owner->name);
        $clinician = $this->staffUser([ShopScreen::HealthClinical]);
        $this->actingAs($clinician);
        $this->passSecondStep($clinician);
        $this->get(route('patients.access-log', $this->asad))->assertForbidden();

        $this->expectException(LogicException::class);
        AccessLog::firstOrFail()->update(['actor' => 'Someone else']);
    }
}
