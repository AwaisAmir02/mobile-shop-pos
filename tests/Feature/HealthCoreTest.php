<?php

namespace Tests\Feature;

use App\Actions\ClinicalRecords;
use App\Actions\Doctors;
use App\Actions\LabOrders;
use App\Actions\Opd;
use App\Actions\PatientPrescriptions;
use App\Actions\Visits;
use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\LabFlag;
use App\Enums\SaleLineKind;
use App\Models\AccessLog;
use App\Models\ClinicalAmendment;
use App\Models\LabTest;
use App\Models\SaleItem;
use App\Models\Visit;
use App\Support\AuditTrail;
use App\Support\StaffEarnings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/** The OPD from token to bill: visit record, signing and amending, prescription, a test, and the doctor's share. */
class HealthCoreTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic();
    }

    public function test_walk_in_tokens_count_per_doctor(): void
    {
        $other = Doctors::save($this->shop->id, ['name' => 'Dr Imran', 'consultation_fee' => 1000]);

        $first = Opd::book($this->asad, $this->ayesha->employee_id, '2026-11-10', null, null, $this->owner->id);
        $second = Opd::book($this->bilal, $this->ayesha->employee_id, '2026-11-10', null, null, $this->owner->id);
        $elsewhere = Opd::book($this->bilal, $other->employee_id, '2026-11-10', null, null, $this->owner->id);

        $this->assertSame([1, 2, 1], [$first->queue_number, $second->queue_number, $elsewhere->queue_number]);
        $this->assertSame($this->asad->id, $first->patient_id);
        $this->assertSame('1500.00', (string) $first->services->first()->price);
    }

    public function test_a_visit_is_encrypted_signed_amended_and_billed_with_the_doctors_share(): void
    {
        $token = Opd::book($this->asad, $this->ayesha->employee_id, '2026-11-10', null, null, $this->owner->id);
        $visit = Visits::start($this->asad, null, $token, $this->owner);
        $this->assertSame(AppointmentStatus::InService, $token->fresh()->status);

        Visits::save($visit, ['complaint' => 'Fever 3 days', 'diagnosis' => 'Viral fever', 'icd_code' => 'b34.9', 'bp_systolic' => 120, 'bp_diastolic' => 80], $this->owner);
        $raw = DB::table('visits')->where('id', $visit->id)->first();
        $this->assertStringNotContainsString('Viral', (string) $raw->diagnosis);
        $this->assertSame('B34.9', $raw->icd_code);

        Visits::sign($visit, $this->owner);
        $visit = $visit->fresh();

        try {
            $visit->update(['diagnosis' => 'Dengue']);
            $this->fail('A signed visit was edited.');
        } catch (LogicException) {
        }

        ClinicalRecords::amend($visit, 'diagnosis', 'Dengue fever', 'NS1 came back positive', $this->owner);
        $this->assertSame('Dengue fever', $visit->fresh()->diagnosis);
        $amendment = ClinicalAmendment::firstOrFail();
        $this->assertSame('Viral fever', $amendment->before);

        $cbc = LabTest::where('name', 'like', 'Complete Blood%')->firstOrFail();
        $order = LabOrders::order($this->asad, $cbc, $visit, null, null, $this->owner);
        $hb = $order->results()->where('name', 'Haemoglobin')->firstOrFail();
        $hb->forceFill(['range_low' => 13, 'range_high' => 17])->save();
        LabOrders::enter($order->fresh(), [$hb->id => '10.2'], null, $this->owner);
        $this->assertSame(LabFlag::Low, $hb->fresh()->flag);

        $sale = Visits::bill($visit->fresh(), [], 0, 1500, 'cash', null, $this->owner);
        $this->assertSame(AppointmentStatus::Completed, $token->fresh()->status);
        $consultation = SaleItem::where('sale_id', $sale->id)->where('line_kind', SaleLineKind::Consultation->value)->firstOrFail();
        $this->assertSame($this->ayesha->employee_id, (int) $consultation->performed_by);
        $this->assertSame($sale->id, $order->fresh()->sale_id);

        $this->assertTrue(AccessLog::where('subject_type', 'visit')->where('action', AccessAction::Amended->value)->exists());
        $this->assertGreaterThan(3, AuditTrail::about($this->asad)->count());
    }

    public function test_a_signed_prescription_cant_change_its_medicines(): void
    {
        $visit = Visits::start($this->asad, $this->ayesha->employee_id, null, $this->owner);
        $rx = PatientPrescriptions::create($visit, $this->owner);
        PatientPrescriptions::save($rx, [['medicine' => 'Paracetamol 500mg', 'dose' => '1 tablet', 'frequency' => 'tds', 'days' => 5, 'timing' => 'after_meal']], 'Plenty of fluids', $this->owner);
        $this->assertSame('15', rtrim(rtrim((string) $rx->items->first()->quantity, '0'), '.'));

        PatientPrescriptions::sign($rx, $this->owner);
        $this->expectException(LogicException::class);
        $rx->fresh()->items->first()->update(['dose' => '2 tablets']);
    }
}
