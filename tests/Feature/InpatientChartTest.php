<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\Doctors;
use App\Actions\HospitalSetup;
use App\Actions\InpatientCharts;
use App\Actions\MedicationOrders;
use App\Actions\MedicationRecord;
use App\Enums\AccessAction;
use App\Enums\AuditSubject;
use App\Enums\DischargeType;
use App\Enums\DoseStatus;
use App\Enums\InpatientNoteKind;
use App\Enums\ShopScreen;
use App\Http\Middleware\EndIdleClinicalSession;
use App\Models\AccessLog;
use App\Models\Admission;
use App\Models\Bed;
use App\Models\MedicationDose;
use App\Models\MedicationOrder;
use App\Models\Ward;
use App\Support\DoseSchedule;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * An admission's chart: the doctor's medicine orders and the doses given
 * against them (the MAR), vitals with the ICU readings, dated notes, and
 * who may see them. Chart entries are never edited or deleted, only struck
 * out. Fixture time: 10 Nov 2026, 08:00 UTC (1 pm in Pakistan).
 */
class InpatientChartTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected Ward $ward;

    protected Bed $bedA;

    protected Bed $bedB;

    protected Admission $admission;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $this->ward = HospitalSetup::saveWard($this->shop->id, 'Medical', null);
        $room = HospitalSetup::addRoom($this->ward, 'General', 3000, 2);
        [$this->bedA, $this->bedB] = $room->beds()->orderBy('id')->get()->all();
        $this->admission = Admissions::admit($this->asad, $this->bedA->id, $this->ayesha->employee_id, null, 'Pneumonia', null, 0, null, null, $this->owner, now()->subHours(5));
    }

    public function test_a_twice_daily_order_falls_due_at_its_times_and_each_dose_is_recorded_once(): void
    {
        $order = $this->order(['frequency' => 'bd', 'days' => 5]);
        $this->assertSame($this->ayesha->employee_id, $order->employee_id);
        $this->assertEquals(Carbon::parse('2026-11-15 08:00', 'UTC'), $order->ends_at);

        // BD is 9 am and 9 pm in Pakistan; the order started at 1 pm, so today only 9 pm (16:00 UTC) is due.
        $today = DoseSchedule::slots($order, Carbon::parse('2026-11-09 19:00'), Carbon::parse('2026-11-10 18:59'));
        $this->assertSame(['2026-11-10 16:00'], $today->map->format('Y-m-d H:i')->all());

        $this->travelTo(Carbon::parse('2026-11-10 16:10', 'UTC'));
        $dose = MedicationRecord::record($order, Carbon::parse('2026-11-10 16:00', 'UTC'), DoseStatus::Given, null, $this->owner);
        $this->assertSame($this->owner->id, $dose->user_id);

        $this->assertRefused(fn () => MedicationRecord::record($order, Carbon::parse('2026-11-10 16:00', 'UTC'), DoseStatus::Given, null, $this->owner), 'already on the chart');
        $this->assertRefused(fn () => MedicationRecord::record($order, Carbon::parse('2026-11-10 16:30', 'UTC'), DoseStatus::Given, null, $this->owner), 'due times');
        $this->assertRefused(fn () => MedicationRecord::record($order, null, DoseStatus::Given, null, $this->owner), 'due time');

        // Struck out, it stays on the chart crossed out, and the dose can be recorded again.
        InpatientCharts::strikeOut($dose, 'Wrong patient', $this->owner);
        $this->assertNotNull($dose->fresh()->voided_at);
        MedicationRecord::record($order, Carbon::parse('2026-11-10 16:00', 'UTC'), DoseStatus::Held, 'NPO for scan', $this->owner);
        $day = MedicationRecord::day(MedicationOrder::with('doses')->get(), '2026-11-10');
        $this->assertSame('held', $day[0]['slots'][0]['state']);
        $this->assertCount(1, $day[0]['slots'][0]['struck']);

        // A dose not given needs a reason.
        $this->travelTo(Carbon::parse('2026-11-11 04:10', 'UTC'));
        $this->assertRefused(fn () => MedicationRecord::record($order, Carbon::parse('2026-11-11 04:00', 'UTC'), DoseStatus::Refused, '', $this->owner), 'why');

        // An hour and a half later the 9 am dose shows overdue at the nursing station.
        $this->travelTo(Carbon::parse('2026-11-11 05:30', 'UTC'));
        $this->assertSame(['due' => 0, 'overdue' => 1], MedicationRecord::pending(MedicationOrder::with('doses')->get())[$this->admission->id]);
    }

    public function test_an_order_is_never_edited_and_stopping_or_discharge_ends_its_doses(): void
    {
        $order = $this->order(['frequency' => 'od']);

        $this->assertThrows(fn () => $order->forceFill(['dose' => '2 g'])->save(), LogicException::class);
        $this->assertThrows(fn () => $order->delete(), LogicException::class);

        $this->travelTo(Carbon::parse('2026-11-11 06:00', 'UTC'));
        $dose = MedicationRecord::record($order, Carbon::parse('2026-11-11 04:00', 'UTC'), DoseStatus::Given, null, $this->owner);
        $this->assertThrows(fn () => $dose->forceFill(['status' => DoseStatus::Missed])->save(), LogicException::class);
        $this->assertThrows(fn () => $dose->delete(), LogicException::class);

        MedicationOrders::stop($order, 'Course changed', $this->owner);
        $this->assertTrue(DoseSchedule::slots($order->fresh(), now(), now()->addDays(3))->isEmpty());
        $this->assertRefused(fn () => MedicationOrders::stop($order->fresh(), null, $this->owner), 'already stopped');

        $other = $this->order(['frequency' => 'tds']);
        Admissions::discharge($this->admission->fresh(), DischargeType::Recovered, $this->owner, now()->addHour());
        $this->assertNotNull($other->fresh()->stopped_at);
        $this->assertRefused(fn () => $this->order([]), 'left');
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission->fresh(), ['taken_at' => '2026-11-11 12:00', 'pulse' => 80], $this->owner), 'closed');
    }

    public function test_custom_times_stat_and_when_needed_orders(): void
    {
        $this->assertRefused(fn () => $this->order(['frequency' => 'tds', 'times' => '8:00, 16:00']), '3 times');

        $tds = $this->order(['frequency' => 'tds', 'times' => '16:00, 8:00, 0:00']);
        $this->assertSame(['00:00', '08:00', '16:00'], $tds->times);
        $this->assertNull($this->order(['frequency' => 'bd', 'times' => '09:00, 21:00'])->times);

        $stat = $this->order(['frequency' => 'stat', 'starts_at' => '2026-11-10 13:05']);
        $this->assertCount(1, DoseSchedule::slots($stat, now()->subDay(), now()->addDays(2)));
        MedicationRecord::record($stat, Carbon::parse('2026-11-10 08:05', 'UTC'), DoseStatus::Given, null, $this->owner, Carbon::parse('2026-11-10 08:00', 'UTC'));

        $sos = $this->order(['frequency' => 'sos', 'medicine' => 'Paracetamol']);
        $this->assertTrue(DoseSchedule::slots($sos, now()->subDay(), now()->addDays(2))->isEmpty());
        MedicationRecord::record($sos, null, DoseStatus::Given, 'Fever 101', $this->owner);
        $this->assertSame(1, MedicationDose::where('medication_order_id', $sos->id)->count());
        MedicationOrders::stop($sos, null, $this->owner);
        $this->assertRefused(fn () => MedicationRecord::record($sos->fresh(), null, DoseStatus::Given, null, $this->owner), 'running');

        $this->assertRefused(fn () => MedicationRecord::record($tds, Carbon::parse('2026-11-11 11:00', 'UTC'), DoseStatus::Given, null, $this->owner), 'due yet');
        $this->assertRefused(fn () => MedicationRecord::record($tds, Carbon::parse('2026-11-10 11:00', 'UTC'), DoseStatus::Given, null, $this->owner,
            Carbon::parse('2026-11-10 09:00', 'UTC')), 'ahead');
    }

    public function test_vitals_and_notes_are_dated_readings_that_are_struck_out_not_edited(): void
    {
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 12:30'], $this->owner), 'at least one');
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 12:30', 'bp_systolic' => 120], $this->owner), 'both');
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 14:00', 'pulse' => 80], $this->owner), 'come yet');
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 07:00', 'pulse' => 80], $this->owner), 'before');
        $this->assertRefused(fn () => InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 12:30', 'spo2' => 120], $this->owner), 'spo2');

        $vital = InpatientCharts::addVitals($this->admission, ['taken_at' => '2026-11-10 12:30', 'bp_systolic' => '110', 'bp_diastolic' => '70', 'spo2' => '94',
            'gcs' => '14', 'respiratory_support' => 'face_mask', 'fio2' => '40', 'intake_ml' => '500', 'output_ml' => '300', 'temperature' => '100.40',
            'note' => 'Drowsy'], $this->owner);
        $this->assertSame(83, $vital->meanArterialPressure());
        $this->assertSame(['40', '500', '100.4', ''], [$vital->reading('fio2'), $vital->reading('intake_ml'), $vital->fresh()->reading('temperature'), $vital->reading('pulse')]);
        $this->assertNotSame('Drowsy', DB::table('inpatient_vitals')->value('note'));

        $note = InpatientCharts::addNote($this->admission, InpatientNoteKind::Doctor, 'Crackles right base. Continue antibiotics.', null, $this->owner);
        $this->assertNotSame('Crackles right base. Continue antibiotics.', DB::table('inpatient_notes')->value('body'));
        $this->assertThrows(fn () => $note->forceFill(['body' => 'Changed'])->save(), LogicException::class);

        $this->assertRefused(fn () => InpatientCharts::strikeOut($note, ' ', $this->owner), 'why');
        InpatientCharts::strikeOut($note, 'Wrong patient', $this->owner);
        $this->assertRefused(fn () => InpatientCharts::strikeOut($note->fresh(), 'Again', $this->owner), 'already');
        $this->assertSame('Crackles right base. Continue antibiotics.', $note->fresh()->body);
    }

    public function test_the_chart_is_clinical_only_and_a_limited_doctor_sees_only_their_own_patients(): void
    {
        $other = Doctors::save($this->shop->id, ['name' => 'Omar Farooq', 'consultation_fee' => 1000, 'share_percent' => 0]);
        $bilals = Admissions::admit($this->bilal, $this->bedB->id, $other->employee_id, null, null, null, 0, null, null, $this->owner);
        $this->order(['medicine' => 'Amoxicillin']);

        $desk = $this->staffUser([ShopScreen::HealthDesk]);
        $this->actingAs($desk);
        $this->get(route('admissions.chart', $this->admission))->assertForbidden();
        $this->get(route('nursing.index'))->assertForbidden();
        $this->get(route('admissions.show', $this->admission))->assertOk()->assertDontSee('data-open-chart', false);

        $doctor = $this->staffUser([ShopScreen::HealthClinical, ShopScreen::HealthDesk], true, $this->ayesha->employee_id);
        $this->actingAs($doctor);
        $this->passSecondStep($doctor);
        $this->get(route('admissions.chart', $this->admission))->assertOk()->assertSee('Amoxicillin')->assertSee('data-chart-medicines', false);
        $this->get(route('admissions.chart', $bilals))->assertNotFound();
        $this->get(route('nursing.index'))->assertOk()->assertSee('Asad Ali')->assertDontSee('Bilal Asad');
        $this->get(route('admissions.show', $this->admission))->assertSee('data-open-chart', false);

        // Opening the chart is in the patient's access log, without the medicine in it.
        $this->assertTrue(AccessLog::where('subject_type', AuditSubject::Admission->value)->where('action', AccessAction::Viewed->value)
            ->where('user_id', $doctor->id)->where('detail', 'Chart')->exists());
        $this->assertFalse(AccessLog::where('detail', 'like', '%Amoxicillin%')->exists());

        // A Livewire call on another doctor's patient is refused, whatever the browser sends.
        Livewire::test('admissions.chart.medicines', ['admissionId' => $bilals->id])->assertStatus(404);
    }

    public function test_the_chart_screens_record_a_dose_vitals_in_an_icu_and_a_note(): void
    {
        $order = $this->order(['frequency' => 'od', 'starts_at' => '2026-11-10 12:00']);
        HospitalSetup::setIcu($this->ward, true);
        $this->travelTo(Carbon::parse('2026-11-11 04:20', 'UTC'));
        // The clock jumped a night: count the owner as active now, not idle since yesterday.
        $this->withSession([EndIdleClinicalSession::KEY => now()->getTimestamp()]);

        Livewire::test('admissions.chart.medicines', ['admissionId' => $this->admission->id])
            ->assertSee('data-dose-state="due"', false)
            ->call('openDose', $order->id, Carbon::parse('2026-11-11 04:00', 'UTC')->toIso8601String())
            ->call('saveDose')->assertHasNoErrors()
            ->assertSee('data-dose-state="given"', false);
        $this->assertSame(1, MedicationDose::count());

        $this->get(route('admissions.chart', ['admission' => $this->admission, 'tab' => 'vitals']))->assertOk()->assertSee('ICU');
        Livewire::test('admissions.chart.vitals', ['admissionId' => $this->admission->id, 'icu' => true])
            ->assertSet('showIcu', true)
            ->call('openForm')->set('form.pulse', '96')->set('form.intake_ml', '800')->set('form.output_ml', '500')->call('save')->assertHasNoErrors()
            ->assertSee('+300 ml');

        Livewire::test('admissions.chart.notes', ['admissionId' => $this->admission->id])
            ->set('noteBody', 'Settled overnight.')->call('save')->assertHasNoErrors()->assertSee('Settled overnight.');

        $this->get(route('nursing.index'))->assertOk()->assertSee('data-nursing-patient="'.$this->admission->id.'"', false)->assertSee('ICU');
    }

    /** @param  array<string, mixed>  $fields */
    protected function order(array $fields): MedicationOrder
    {
        return MedicationOrders::write($this->admission->fresh(), $fields + ['medicine' => 'Ceftriaxone', 'dose' => '1 g', 'route' => 'iv', 'frequency' => 'bd',
            'starts_at' => '2026-11-10 13:00', 'employee_id' => $this->ayesha->employee_id], $this->owner);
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
