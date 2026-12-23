<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\HospitalSetup;
use App\Actions\LabOrders;
use App\Actions\Opd;
use App\Actions\PatientPrescriptions;
use App\Actions\Visits;
use App\Models\LabTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/** Every Health screen and printout opens, for a clinic and for a hospital, with records on it. */
class HealthScreensTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    public function test_every_clinic_screen_opens(): void
    {
        $this->openClinic();
        [$token, $visit, $rx, $lab] = $this->someRecords();

        foreach ([
            route('patients.index'), route('patients.show', $this->asad), route('patients.records', $this->asad), route('patients.access-log', $this->asad),
            route('opd.index'), route('visits.show', $visit), route('lab.index'), route('lab.show', $lab), route('dispensary.index'), route('claims.index'),
            route('health-setup.index'), route('health-setup.index', ['tab' => 'tests']), route('health-setup.index', ['tab' => 'payers']),
            route('health-setup.index', ['tab' => 'privacy']), route('health-report.index'),
            route('health.print', ['kind' => 'token', 'id' => $token->id]), route('health.print', ['kind' => 'prescription', 'id' => $rx->id]),
            route('health.print', ['kind' => 'lab', 'id' => $lab->id]),
        ] as $url) {
            $this->assertOpens($url);
        }
        $this->assertNoFailures();

        // Hospital-only screens are not a clinic's.
        $this->get(route('wards.index'))->assertNotFound();
        $this->get(route('theatre.index'))->assertNotFound();
    }

    public function test_every_hospital_screen_opens(): void
    {
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $ward = HospitalSetup::saveWard($this->shop->id, 'General', null);
        $room = HospitalSetup::addRoom($ward, 'Room 1', 3000, 2);
        HospitalSetup::saveTheatre($this->shop->id, 'OT 1');
        $admission = Admissions::admit($this->asad, $room->beds()->first()->id, $this->ayesha->employee_id, null, 'Pneumonia', 'J18.9', 10000, 'cash', null, $this->owner);

        foreach ([
            route('wards.index'), route('admissions.show', $admission->id), route('theatre.index'), route('health-setup.index', ['tab' => 'wards']),
            route('health.print', ['kind' => 'bill', 'id' => $admission->id]), route('health.print', ['kind' => 'discharge', 'id' => $admission->id]),
            route('health-report.index'), route('patients.show', $this->asad),
        ] as $url) {
            $this->assertOpens($url);
        }
        $this->assertNoFailures();
    }

    /** @var list<string> */
    protected array $failures = [];

    protected function assertOpens(string $url): void
    {
        $response = $this->get($url);
        if ($response->getStatusCode() !== 200) {
            $message = $response->exception?->getMessage() ?? '';
            $this->failures[] = $url.' -> '.$response->getStatusCode().' '.mb_substr($message, 0, 300);
        }
    }

    protected function assertNoFailures(): void
    {
        $this->assertSame([], $this->failures, implode("\n", $this->failures));
    }

    /** @return array{0: \App\Models\Appointment, 1: \App\Models\Visit, 2: \App\Models\PatientPrescription, 3: \App\Models\LabOrder} */
    protected function someRecords(): array
    {
        $token = Opd::book($this->asad, $this->ayesha->employee_id, '2026-11-10', null, null, $this->owner->id);
        $visit = Visits::start($this->asad, null, $token, $this->owner);
        Visits::save($visit, ['complaint' => 'Cough', 'diagnosis' => 'URTI', 'icd_code' => 'J06.9'], $this->owner);
        $rx = PatientPrescriptions::create($visit, $this->owner);
        PatientPrescriptions::save($rx, [['medicine' => 'Paracetamol 500mg', 'dose' => '1 tablet', 'frequency' => 'tds', 'days' => 3, 'timing' => 'after_meal']], 'Rest', $this->owner);
        PatientPrescriptions::sign($rx, $this->owner);
        $lab = LabOrders::order($this->asad, LabTest::firstOrFail(), $visit, null, null, $this->owner);

        return [$token, $visit, $rx, $lab];
    }
}
