<?php

namespace Tests\Feature;

use App\Actions\BiometricDevices;
use App\Actions\ClassAttendance;
use App\Actions\SchoolAlerts;
use App\Actions\StudentCheckIns;
use App\Enums\AttendanceStatus;
use App\Enums\CheckInSource;
use App\Models\BiometricCommand;
use App\Models\BiometricDevice;
use App\Models\BiometricTemplate;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\StudentAttendance;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * Fingerprint and ID card check-in for students (Education P2): an optional
 * faster way to mark the day, on the shop's one PIN range, only after a
 * guardian's consent, the fingerprint kept on the device only; the teacher's
 * mark always wins and a missing punch is never an absence.
 */
class StudentCheckInTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected BiometricDevice $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('school', ['student_late_after' => '08:00:00']);
        $this->device = BiometricDevices::register($this->shop->id, ['name' => 'Gate', 'serial_number' => 'SCH0001']);
    }

    protected function punch(int $pin, string $time): \Illuminate\Testing\TestResponse
    {
        return $this->call('POST', '/iclock/cdata?SN=SCH0001&table=ATTLOG&Stamp=1', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "{$pin}\t2026-11-10 {$time}\t0\t1\t0\t0\n");
    }

    protected function enrol($student): int
    {
        StudentCheckIns::consent($student, 'Imran Khan', $this->owner->id);
        StudentCheckIns::sendToDevices($student->fresh());

        return (int) $student->fresh()->attendance_pin;
    }

    public function test_a_child_goes_on_the_device_only_with_consent_on_the_one_pin_range(): void
    {
        try {
            StudentCheckIns::sendToDevices($this->ali);
            $this->fail('Sent without consent.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('consent', $e->errors()['device'][0]);
        }

        $teacher = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Miss Nadia', 'rate' => 30000, 'joined_on' => '2026-01-01']);
        BiometricDevices::sendStaff($teacher);
        $member = new Customer(['name' => 'Walk-in']);
        $member->shop_id = $this->shop->id;
        $member->forceFill(['member_no' => 7])->save();

        $pin = $this->enrol($this->ali);
        $this->assertSame(8, $pin, 'After staff (1) and the highest member number (7)');
        $this->assertSame("DATA UPDATE USERINFO PIN=8\tName=Ali\tPri=0\tPasswd=\tCard=\tGrp=1", BiometricCommand::latest('id')->value('command'));
        $this->assertSame('Imran Khan', $this->ali->fresh()->biometric_consent_guardian);

        StudentCheckIns::withdraw($this->ali->fresh());
        $this->assertSame('DATA DELETE USERINFO PIN=8', BiometricCommand::latest('id')->value('command'));
        $this->assertNull($this->ali->fresh()->biometric_consent_at);
    }

    public function test_a_punch_marks_present_or_late_and_never_overrides_the_teacher(): void
    {
        $ali = $this->enrol($this->ali);
        $hamza = $this->enrol($this->hamza);
        ClassAttendance::save($this->fiveB, '2026-11-10', [$this->hamza->id => 'leave'], $this->owner);

        $this->punch($ali, '08:10:00')->assertOk()->assertSee('OK: 1');
        $this->punch($hamza, '07:45:00')->assertOk()->assertSee('OK: 0');

        $mark = StudentAttendance::where('student_id', $this->ali->id)->firstOrFail();
        $this->assertSame([AttendanceStatus::Late, CheckInSource::Device, $this->fiveA->id], [$mark->status, $mark->source, $mark->class_section_id]);
        $this->assertSame(AttendanceStatus::Leave, StudentAttendance::where('student_id', $this->hamza->id)->firstOrFail()->status);

        // The teacher's register can still change a punch's mark, and then it is theirs.
        ClassAttendance::save($this->fiveA, '2026-11-10', [$this->ali->id => 'present'], $this->owner);
        $this->assertSame([AttendanceStatus::Present, null], [$mark->fresh()->status, $mark->fresh()->source]);
    }

    public function test_a_missing_punch_is_never_an_absence_or_an_alert(): void
    {
        $this->enrol($this->ali);
        $this->shop->update(['whatsapp_messaging_enabled' => true]);

        $this->assertSame(0, StudentAttendance::count());
        $this->assertSame(0, SchoolAlerts::sendDue(app(CustomerNotifications::class))['absences']);
    }

    public function test_a_childs_fingerprint_template_is_never_kept_even_when_members_are(): void
    {
        $this->device->update(['remove_expired' => true]);
        $pin = $this->enrol($this->ali);

        $this->call('POST', '/iclock/cdata?SN=SCH0001&table=OPERLOG&Stamp=5', [], [], [], ['CONTENT_TYPE' => 'text/plain'], "FP PIN={$pin}\tFID=6\tSize=8\tValid=1\tTMP=QUJDREVGR0g=\nFP PIN=500\tFID=1\tSize=8\tValid=1\tTMP=QUJDREVGR0g=\n")->assertOk();

        $this->assertSame([500], BiometricTemplate::pluck('pin')->all());
    }

    public function test_the_id_card_scanned_at_the_gate_marks_the_day(): void
    {
        $code = StudentCheckIns::code($this->sara);

        Livewire::test('student-attendance.index')->set('scan', $code)->call('scanCard');
        $this->assertSame(AttendanceStatus::Late, StudentAttendance::where('student_id', $this->sara->id)->firstOrFail()->status, 'After 08:00 (it is 13:00 in Karachi)');
        $this->assertSame(['name' => 'Sara', 'mark' => null], StudentCheckIns::scan($this->shop->id, $code, $this->owner->id), 'Once a day');

        $this->expectException(ValidationException::class);
        StudentCheckIns::scan($this->shop->id, 'HOKS:somebadge', $this->owner->id);
    }

    public function test_leaving_takes_the_child_off_the_device(): void
    {
        $pin = $this->enrol($this->ali);
        \App\Actions\Students::markLeft($this->ali->fresh(), '2026-11-10', null);

        $this->assertSame('DATA DELETE USERINFO PIN='.$pin, BiometricCommand::latest('id')->value('command'));
        $this->punch($pin, '07:50:00')->assertSee('OK: 0');
    }
}
