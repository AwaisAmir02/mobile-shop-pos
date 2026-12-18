<?php

namespace App\Actions;

use App\Enums\AttendanceStatus;
use App\Enums\CheckInSource;
use App\Enums\EducationTool;
use App\Enums\StudentStatus;
use App\Models\BiometricDevice;
use App\Models\Shop;
use App\Models\Student;
use App\Models\StudentAttendance;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A faster way in for student attendance (Education group P2): a punch on the
 * fingerprint device or the student's ID card QR scanned at the gate. An
 * addition to the teacher's register, never a replacement:
 *
 * - a punch or scan marks the child Present for the day, or Late after the
 *   school's cut-off time (shops.student_late_after);
 * - once the teacher has marked the child for the day, their mark stands
 *   (a punch never changes it), and the teacher's register can always
 *   change a punch's mark;
 * - a child with no punch is never marked Absent by it, so no absence alert
 *   comes from a missing punch: only the teacher marks Absent.
 *
 * Fingerprints of children: a child goes on the device only with a
 * guardian's consent recorded (who and when), on the shop's one PIN range
 * with members and staff (BiometricDevices::nextPin). The fingerprint itself
 * is enrolled on the device and stays there: we never keep a child's
 * template (BiometricDevices::keepTemplates leaves students' PINs out).
 */
class StudentCheckIns
{
    /** What a student's ID card QR holds (staff badges are CheckIns::STAFF_PREFIX). */
    public const PREFIX = 'HOKT:';

    public static function code(Student $student): string
    {
        if ($student->badge_token === null) {
            do {
                $token = Str::random(24);
            } while (Student::withoutGlobalScopes()->where('badge_token', $token)->exists());

            $student->forceFill(['badge_token' => $token])->save();
        }

        return self::PREFIX.$student->badge_token;
    }

    /** Records the guardian's consent to the child's fingerprint (required before it goes on a device). */
    public static function consent(Student $student, string $guardian, ?int $userId): void
    {
        $guardian = trim($guardian);

        if ($guardian === '') {
            throw ValidationException::withMessages(['consentGuardian' => 'Enter the name of the parent or guardian who agreed.']);
        }

        $student->forceFill(['biometric_consent_at' => now(), 'biometric_consent_by' => $userId, 'biometric_consent_guardian' => mb_substr($guardian, 0, 100)])->save();
    }

    /** Consent withdrawn: the child is taken off every device; the record of consent is cleared. */
    public static function withdraw(Student $student): void
    {
        BiometricDevices::removeStudent($student);
        $student->forceFill(['biometric_consent_at' => null, 'biometric_consent_by' => null, 'biometric_consent_guardian' => null])->save();
    }

    /** Puts the child on the school's devices (after consent); returns how many devices it was queued to. */
    public static function sendToDevices(Student $student): int
    {
        if (! $student->hasBiometricConsent()) {
            throw ValidationException::withMessages(['device' => 'Record the parent\'s or guardian\'s consent before adding a child\'s fingerprint.']);
        }

        if ($student->status !== StudentStatus::Active) {
            throw ValidationException::withMessages(['device' => 'Only a student studying here can be added to the device.']);
        }

        return BiometricDevices::sendStudent($student);
    }

    /**
     * A device punch for a student's PIN: null when the PIN isn't a student's
     * (so it is staff's or a member's), false when nothing changed, true when marked.
     */
    public static function fromDevice(BiometricDevice $device, int $pin, CarbonInterface $at): ?bool
    {
        $student = Student::withoutGlobalScopes()->where('shop_id', $device->shop_id)->where('attendance_pin', $pin)->first();

        if ($student === null) {
            return null;
        }

        // A student's PIN with student attendance off its plan marks nothing, and isn't anyone else's punch.
        if (! \App\Models\Shop::find($device->shop_id)?->planAllowsRow(\App\Support\PlanCatalogue::toolKey(\App\Enums\EducationTool::StudentAttendance))) {
            return false;
        }

        return self::mark($student, CheckInSource::Device, $at, null) !== null;
    }

    /**
     * A student card scanned at the gate.
     *
     * @return array{name: string, mark: ?StudentAttendance}
     */
    public static function scan(int $shopId, string $code, ?int $userId): array
    {
        $code = trim($code);
        $student = str_starts_with($code, self::PREFIX)
            ? Student::withoutGlobalScopes()->where('shop_id', $shopId)->where('badge_token', substr($code, strlen(self::PREFIX)))->first()
            : null;

        if ($student === null || $student->status !== StudentStatus::Active) {
            throw ValidationException::withMessages(['scan' => 'That card isn\'t one of this school\'s student cards.']);
        }

        return ['name' => $student->name, 'mark' => self::mark($student, CheckInSource::Qr, now(), $userId)];
    }

    /**
     * Marks the day from a punch or scan: Present, or Late after the cut-off.
     * Returns the new mark, or null when the day was already marked (the
     * teacher's mark, or an earlier punch, stands).
     */
    public static function mark(Student $student, CheckInSource $source, CarbonInterface $at, ?int $userId): ?StudentAttendance
    {
        $shop = Shop::find($student->shop_id);

        if ($shop === null || ! $shop->usesTool(EducationTool::StudentAttendance) || $student->status !== StudentStatus::Active) {
            return null;
        }

        $local = CarbonImmutable::instance($at)->timezone('Asia/Karachi');
        $cutoff = $shop->student_late_after !== null ? Timetable::time(substr((string) $shop->student_late_after, 0, 8)) : null;
        $status = $cutoff !== null && $local->format('H:i:s') > $cutoff ? AttendanceStatus::Late : AttendanceStatus::Present;

        return DB::transaction(function () use ($student, $source, $local, $status, $userId) {
            $existing = StudentAttendance::withoutGlobalScopes()->where('student_id', $student->id)->whereDate('date', $local->toDateString())->lockForUpdate()->first();

            if ($existing !== null) {
                return null;
            }

            $row = new StudentAttendance(['student_id' => $student->id, 'class_section_id' => $student->class_section_id, 'date' => $local->toDateString(), 'status' => $status, 'source' => $source, 'user_id' => $userId]);
            $row->shop_id = $student->shop_id;

            try {
                $row->save();
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                return null;
            }

            return $row;
        });
    }

    /** The school's late cut-off ("08:15"), or none. */
    public static function setLateAfter(Shop $shop, ?string $time): void
    {
        $value = filled($time) ? Timetable::time($time) : null;

        if (filled($time) && $value === null) {
            throw ValidationException::withMessages(['lateAfter' => 'Enter a time like 08:15, or leave it blank.']);
        }

        $shop->forceFill(['student_late_after' => $value])->save();
    }
}
