<?php

namespace App\Actions;

use App\Enums\FeeChargeKind;
use App\Enums\Gender;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\Customer;
use App\Models\FeeHead;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use App\Models\StudentFee;
use App\Support\PhoneNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Students and their families (Education group). A family is a Customer: an
 * existing one, or one made here from the parent's name and phone, so
 * siblings share one family, one set of fee vouchers and one parent link.
 *
 * Kept to the minimum about children (no B-Form / CNIC, no medical notes).
 * The photo is on the private disk, like a prescription photo, and only the
 * school's signed-in staff can open it (route students.photo).
 *
 * Leaving and erasing (the retention rule, docs/student-data.md): a student
 * who leaves stays on record, because the fee bills they were on are part of
 * the school's accounts; their photo is deleted when they leave, and they
 * come off the fingerprint device and out of their batches. Once left,
 * the school can erase their personal details (erase()): the name becomes
 * "Former student" plus the admission number, the date of birth, gender,
 * roll number, reason, home address, transport stop, card choices and
 * fingerprint consent are cleared, the ID card stops working, and their
 * attendance and marks are deleted. Fee
 * lines never held the name, so the bills stay whole. Nothing is erased
 * automatically.
 */
class Students
{
    public const PHOTO_DISK = 'local';

    public const PHOTO_MAX_KB = 2048;

    public const RELATIONS = ['Father', 'Mother', 'Guardian', 'Self'];

    /**
     * An academy's student may be in batches only, with no class; everyone
     * else needs a class and section.
     *
     * @return array<string, mixed>
     */
    public static function rules(int $shopId): array
    {
        $batchesOnly = \App\Models\Shop::find($shopId)?->usesTool(\App\Enums\EducationTool::Batches) ?? false;

        return [
            'name' => ['required', 'string', 'max:100'],
            'guardian_relation' => ['nullable', Rule::in(self::RELATIONS)],
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'admitted_on' => ['required', 'date'],
            'class_section_id' => [$batchesOnly ? 'nullable' : 'required', Rule::exists('class_sections', 'id')->where('shop_id', $shopId)],
            'roll_no' => ['nullable', 'string', 'max:20'],
            'home_address' => ['nullable', 'string', 'max:300'],
            'card_show_phone' => ['nullable', 'boolean'],
            'card_show_address' => ['nullable', 'boolean'],
            'concession_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'photo' => ['nullable', 'image', 'max:'.self::PHOTO_MAX_KB],
        ];
    }

    /**
     * Admits a student into a family: $family is an existing Customer id, or
     * the parent's name and phone for a new family (an existing family with
     * that phone is used instead, so a second child joins their sibling).
     *
     * @param  array<string, mixed>  $fields  rules() keys
     * @param  array{customer_id?: ?int, name?: ?string, phone?: ?string}  $family
     * @param  array<int, mixed>  $feeOverrides  fee_head_id => amount ('' = class amount)
     * @param  list<int>  $oneOffHeads  one-off heads (admission, security…) to charge on the family's next voucher
     */
    public static function admit(int $shopId, array $fields, array $family, array $feeOverrides = [], array $oneOffHeads = [], ?int $userId = null): Student
    {
        $data = validator($fields, self::rules($shopId))->validate();

        return DB::transaction(function () use ($shopId, $data, $family, $feeOverrides, $oneOffHeads, $userId) {
            $customer = self::familyFor($shopId, $family);

            $student = new Student([
                'customer_id' => $customer->id,
                'name' => trim($data['name']),
                'guardian_relation' => $data['guardian_relation'] ?? null,
                'gender' => $data['gender'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'admitted_on' => $data['admitted_on'],
                'class_section_id' => filled($data['class_section_id'] ?? null) ? (int) $data['class_section_id'] : null,
                'roll_no' => filled($data['roll_no'] ?? null) ? trim($data['roll_no']) : null,
                'concession_percent' => round((float) ($data['concession_percent'] ?? 0), 2),
            ] + self::privateFields($data));
            $student->shop_id = $shopId;
            $student->admission_no = self::nextAdmissionNo($shopId);
            $student->save();

            self::storePhoto($student, $data['photo'] ?? null);
            self::setFeeOverrides($student, $feeOverrides);
            StudentEnrollment::create(['shop_id' => $shopId, 'student_id' => $student->id, 'class_section_id' => $student->class_section_id, 'from_date' => $student->admitted_on->toDateString()]);

            self::chargeOneOffs($student, $oneOffHeads, $userId);

            return $student;
        });
    }

    /** @param  array<string, mixed>  $fields  rules() keys (photo optional: none keeps the old one) */
    public static function update(Student $student, array $fields, array $feeOverrides = []): Student
    {
        $data = validator($fields, self::rules($student->shop_id))->validate();

        return DB::transaction(function () use ($student, $data, $feeOverrides) {
            $section = filled($data['class_section_id'] ?? null) ? (int) $data['class_section_id'] : null;
            $moved = $student->class_section_id !== $section;

            $student->fill([
                'name' => trim($data['name']),
                'guardian_relation' => $data['guardian_relation'] ?? null,
                'gender' => $data['gender'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'admitted_on' => $data['admitted_on'],
                'roll_no' => filled($data['roll_no'] ?? null) ? trim($data['roll_no']) : null,
                'concession_percent' => round((float) ($data['concession_percent'] ?? 0), 2),
            ] + self::privateFields($data))->save();

            if ($moved) {
                self::move($student, $section, now('Asia/Karachi')->toDateString());
            }

            self::storePhoto($student, $data['photo'] ?? null);
            self::setFeeOverrides($student, $feeOverrides);

            return $student->fresh();
        });
    }

    /** Moves a student to another section from a date (a section change or a promotion), keeping the history. */
    public static function move(Student $student, ?int $sectionId, string $from): void
    {
        DB::transaction(function () use ($student, $sectionId, $from) {
            StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)->whereNull('to_date')->update(['to_date' => $from]);
            StudentEnrollment::create(['shop_id' => $student->shop_id, 'student_id' => $student->id, 'class_section_id' => $sectionId, 'from_date' => $from]);
            $student->forceFill(['class_section_id' => $sectionId])->save();
        });
    }

    /**
     * Promotion: everyone studying in one section moves to another (Class 5-A
     * to Class 6-A at the new session), from a date.
     *
     * @return int how many moved
     */
    public static function promote(int $shopId, int $fromSectionId, int $toSectionId, string $from): int
    {
        if ($fromSectionId === $toSectionId) {
            throw ValidationException::withMessages(['promoteTo' => 'Choose a different section to move them to.']);
        }

        if (ClassSection::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', [$fromSectionId, $toSectionId])->count() !== 2) {
            throw ValidationException::withMessages(['promoteTo' => 'Choose two of your sections.']);
        }

        $students = Student::withoutGlobalScopes()->where('shop_id', $shopId)->where('class_section_id', $fromSectionId)->where('status', StudentStatus::Active->value)->get();

        foreach ($students as $student) {
            self::move($student, $toSectionId, $from);
        }

        return $students->count();
    }

    /** The student left: no new vouchers or attendance from now; their photo is deleted. */
    public static function markLeft(Student $student, string $leftOn, ?string $reason): void
    {
        DB::transaction(function () use ($student, $leftOn, $reason) {
            StudentEnrollment::withoutGlobalScopes()->where('student_id', $student->id)->whereNull('to_date')->update(['to_date' => $leftOn]);
            self::deletePhoto($student);
            Batches::leaveAll($student, $leftOn);
            BiometricDevices::removeStudent($student);
            $student->forceFill([
                'status' => StudentStatus::Left,
                'left_on' => $leftOn,
                'left_reason' => filled($reason) ? mb_substr(trim($reason), 0, 150) : null,
                'photo_path' => null,
            ])->save();
        });
    }

    /** Back on the rolls in the same section. */
    public static function rejoin(Student $student, string $from): void
    {
        if ($student->erased_at !== null) {
            throw ValidationException::withMessages(['student' => 'This student\'s details were erased. Admit them as a new student.']);
        }

        DB::transaction(function () use ($student, $from) {
            StudentEnrollment::create(['shop_id' => $student->shop_id, 'student_id' => $student->id, 'class_section_id' => $student->class_section_id, 'from_date' => $from]);
            $student->forceFill(['status' => StudentStatus::Active, 'left_on' => null, 'left_reason' => null])->save();
        });
    }

    /** Clears a student's personal details once they have left (see the class docblock). */
    public static function erase(Student $student): void
    {
        if ($student->status !== StudentStatus::Left) {
            throw ValidationException::withMessages(['student' => 'Mark the student as left before erasing their details.']);
        }

        DB::transaction(function () use ($student) {
            self::deletePhoto($student);
            BiometricDevices::removeStudent($student);
            StudentAttendance::withoutGlobalScopes()->where('student_id', $student->id)->delete();
            \App\Models\ExamMark::withoutGlobalScopes()->where('student_id', $student->id)->delete();
            $student->forceFill([
                'name' => 'Former student '.$student->admission_no,
                'gender' => null,
                'date_of_birth' => null,
                'roll_no' => null,
                'left_reason' => null,
                'photo_path' => null,
                'home_address' => null,
                'transport_route_id' => null,
                'transport_stop' => null,
                'badge_token' => null,
                'biometric_consent_at' => null,
                'biometric_consent_by' => null,
                'biometric_consent_guardian' => null,
                'card_show_phone' => null,
                'card_show_address' => null,
                'erased_at' => now(),
            ])->save();
        });
    }

    /**
     * The private fields a form may set: the home address and the ID card
     * choices (null = the school's setting). Left out of the form = unchanged.
     *
     * @return array<string, mixed>
     */
    protected static function privateFields(array $data): array
    {
        $fields = [];

        if (array_key_exists('home_address', $data)) {
            $fields['home_address'] = filled($data['home_address']) ? trim($data['home_address']) : null;
        }

        foreach (['card_show_phone', 'card_show_address'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $data[$key] === null ? null : (bool) $data[$key];
            }
        }

        return $fields;
    }

    /** The next admission number for the shop: ADM-0001, ADM-0002… */
    public static function nextAdmissionNo(int $shopId): string
    {
        $last = Student::withoutGlobalScopes()->where('shop_id', $shopId)->where('admission_no', 'like', 'ADM-%')->lockForUpdate()
            ->pluck('admission_no')->map(fn (string $no) => (int) substr($no, 4))->max() ?? 0;

        return 'ADM-'.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }

    /** The family for a new student: the chosen customer, or one found or made from the parent's phone. */
    public static function familyFor(int $shopId, array $family): Customer
    {
        if (! empty($family['customer_id'])) {
            return Customer::withoutGlobalScopes()->where('shop_id', $shopId)->findOrFail((int) $family['customer_id']);
        }

        $name = trim((string) ($family['name'] ?? ''));
        $phone = trim((string) ($family['phone'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['familyName' => 'Enter the parent\'s name.']);
        }

        if ($phone === '' || PhoneNumber::normalize($phone) === null) {
            throw ValidationException::withMessages(['familyPhone' => 'Enter the parent\'s mobile number, for fee notices and the parent link.']);
        }

        $existing = Customer::withoutGlobalScopes()->where('shop_id', $shopId)->where('phone_normalized', PhoneNumber::normalize($phone))->orderBy('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        $customer = new Customer(['name' => mb_substr($name, 0, 100), 'phone' => $phone]);
        $customer->shop_id = $shopId;
        $customer->save();

        return $customer;
    }

    /** @param  array<int, mixed>  $overrides  fee_head_id => amount; '' or null removes it */
    public static function setFeeOverrides(Student $student, array $overrides): void
    {
        $heads = FeeHead::withoutGlobalScopes()->where('shop_id', $student->shop_id)->pluck('id')->all();

        foreach ($overrides as $headId => $amount) {
            if (! in_array((int) $headId, $heads, true)) {
                continue;
            }

            if ($amount === '' || $amount === null) {
                StudentFee::withoutGlobalScopes()->where('student_id', $student->id)->where('fee_head_id', (int) $headId)->delete();

                continue;
            }

            if (! is_numeric($amount) || (float) $amount < 0) {
                throw ValidationException::withMessages(['feeOverrides.'.$headId => 'Enter an amount of 0 or more, or leave it blank for the class amount.']);
            }

            StudentFee::withoutGlobalScopes()->updateOrCreate(
                ['student_id' => $student->id, 'fee_head_id' => (int) $headId],
                ['shop_id' => $student->shop_id, 'amount' => round((float) $amount, 2)],
            );
        }
    }

    /** One-off heads ticked at admission go on the family's next voucher, at the student's own or the class amount. */
    public static function chargeOneOffs(Student $student, array $headIds, ?int $userId): void
    {
        if ($headIds === []) {
            return;
        }

        $student->loadMissing('section');
        $heads = FeeHead::withoutGlobalScopes()->where('shop_id', $student->shop_id)->where('is_active', true)
            ->where('frequency', \App\Enums\FeeFrequency::OneOff->value)->whereIn('id', array_map('intval', $headIds))->orderBy('sort_order')->orderBy('id')->get();

        foreach ($heads as $head) {
            $amount = (float) (StudentFee::withoutGlobalScopes()->where('student_id', $student->id)->where('fee_head_id', $head->id)->value('amount')
                ?? \App\Models\ClassFee::withoutGlobalScopes()->where('school_class_id', $student->section?->school_class_id)->where('fee_head_id', $head->id)->value('amount') ?? 0);

            if ($amount > 0) {
                FeeVouchers::addCharge(Customer::withoutGlobalScopes()->findOrFail($student->customer_id), FeeChargeKind::Charge, $amount, $head->name, $student->id, $head->id, $userId);
            }
        }
    }

    protected static function storePhoto(Student $student, mixed $photo): void
    {
        if (! $photo instanceof UploadedFile) {
            return;
        }

        $old = $student->photo_path;
        $student->forceFill(['photo_path' => $photo->store('students/'.$student->shop_id, self::PHOTO_DISK)])->save();

        if ($old !== null) {
            Storage::disk(self::PHOTO_DISK)->delete($old);
        }
    }

    protected static function deletePhoto(Student $student): void
    {
        if ($student->photo_path !== null) {
            Storage::disk(self::PHOTO_DISK)->delete($student->photo_path);
        }
    }
}
