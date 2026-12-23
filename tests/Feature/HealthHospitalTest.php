<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\HospitalSetup;
use App\Actions\TheatreBookings;
use App\Enums\AdmissionStatus;
use App\Enums\BedStatus;
use App\Enums\DischargeType;
use App\Enums\SaleLineKind;
use App\Enums\TheatreStatus;
use App\Models\Bed;
use App\Models\OperationTheatre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/** A hospital stay: admit with an advance, charges and a bed move, the theatre, and discharge applying the advance. */
class HealthHospitalTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected Bed $general;

    protected Bed $private;

    protected OperationTheatre $theatre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $ward = HospitalSetup::saveWard($this->shop->id, 'Medical', null);
        $this->general = HospitalSetup::addRoom($ward, 'General', 3000, 2)->beds()->orderBy('id')->first();
        $this->private = HospitalSetup::addRoom($ward, 'Private', 8000, 1)->beds()->first();
        $this->theatre = HospitalSetup::saveTheatre($this->shop->id, 'OT 1');
    }

    public function test_a_stay_is_billed_by_bed_and_the_advance_comes_off_at_discharge(): void
    {
        $admission = Admissions::admit($this->asad, $this->general->id, $this->ayesha->employee_id, null, 'Pneumonia', 'j18.9', 10000, 'cash', null, $this->owner);
        $this->assertSame('IPD-000001', $admission->admission_no);
        $this->assertSame('J18.9', $admission->icd_code);

        // One open stay per patient, one patient per bed.
        $this->assertRefused(fn () => Admissions::admit($this->asad, $this->private->id, null, null, null, null, 0, null, null, $this->owner));
        $this->assertRefused(fn () => Admissions::admit($this->bilal, $this->general->id, null, null, null, null, 0, null, null, $this->owner));

        Admissions::charge($admission, [['kind' => SaleLineKind::Custom->value, 'name' => 'Chest X-ray', 'unit_price' => '2000', 'quantity' => 1]], $this->owner);
        Admissions::transfer($admission, $this->private->id, $this->owner, now()->addHours(30));
        $this->assertSame(BedStatus::Cleaning, $this->general->fresh()->status);

        $booking = TheatreBookings::book($this->asad, ['theatre_id' => $this->theatre->id, 'surgeon_id' => $this->ayesha->employee_id,
            'procedure_name' => 'Chest drain', 'price' => 50000, 'starts_at' => '2026-11-11 09:00', 'duration_minutes' => 60], $admission, $this->owner);
        TheatreBookings::move($booking, TheatreStatus::InProgress);
        TheatreBookings::move($booking->fresh(), TheatreStatus::Done);
        $this->assertSame($admission->id, TheatreBookings::bill($booking->fresh(), $this->owner)->admission_id);

        // 50 hours: two days in General (the move came after the second day began), one in Private.
        Admissions::discharge($admission->fresh(), DischargeType::Recovered, $this->owner, now()->addHours(50));
        $bill = Admissions::runningBill($admission->fresh());

        $this->assertSame(AdmissionStatus::Discharged, $admission->fresh()->status);
        $this->assertSame(2000 + 50000 + 3000 * 2 + 8000.0, $bill['charges']);
        $this->assertSame(10000.0, $bill['paid']);
        $this->assertSame(56000.0, $bill['balance']);
        $this->assertSame(0.0, $bill['held']);
    }

    public function test_the_theatre_refuses_a_clash_and_an_admission_with_charges_cant_be_cancelled(): void
    {
        $admission = Admissions::admit($this->asad, $this->general->id, null, null, null, null, 0, null, null, $this->owner);
        $fields = ['theatre_id' => $this->theatre->id, 'surgeon_id' => $this->ayesha->employee_id, 'procedure_name' => 'Hernia repair',
            'price' => 40000, 'starts_at' => '2026-11-11 09:00', 'duration_minutes' => 90];
        TheatreBookings::book($this->asad, $fields, $admission, $this->owner);

        $this->assertRefused(fn () => TheatreBookings::book($this->bilal, ['starts_at' => '2026-11-11 10:00'] + $fields, null, $this->owner));
        TheatreBookings::book($this->bilal, ['starts_at' => '2026-11-11 10:30'] + $fields, null, $this->owner);

        Admissions::charge($admission, [['kind' => SaleLineKind::Custom->value, 'name' => 'Drip', 'unit_price' => '500', 'quantity' => 1]], $this->owner);
        $this->assertRefused(fn () => Admissions::cancel($admission->fresh(), $this->owner));
    }

    protected function assertRefused(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('It should have been refused.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
