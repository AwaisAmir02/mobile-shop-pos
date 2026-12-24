<?php

namespace Tests\Feature;

use App\Actions\CourseRegistrations;
use App\Actions\CustomerPayments;
use App\Actions\FeeHeads;
use App\Actions\FeeVouchers;
use App\Actions\SchoolClasses;
use App\Actions\SemesterFees;
use App\Actions\Semesters;
use App\Actions\Subjects;
use App\Enums\AcademicMode;
use App\Enums\FeeChargeStatus;
use App\Enums\FeeFrequency;
use App\Models\ClassSection;
use App\Models\CourseRegistration;
use App\Models\Employee;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeVoucher;
use App\Models\SchoolClass;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\ReportQueries\AcademicRecord;
use App\Services\TranscriptPdfService;
use App\Support\GradePoints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * A college running a BS programme in semesters beside its annual FA/FSc
 * classes: course registration, repeats, GPA and CGPA (better attempt counts),
 * publishing, the transcript, and semester fees per credit hour. The annual
 * classes' monthly vouchers are untouched.
 */
class SemesterGpaTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected SchoolClass $bscs;

    protected ClassSection $intake;

    protected Student $ayesha;

    protected Student $bilal;

    protected Subject $cs101;

    protected Subject $math101;

    protected Subject $eng101;

    protected Semester $fall;

    protected Semester $spring;

    protected FeeHead $creditFee;

    protected FeeHead $semesterFee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('college');

        $this->bscs = SchoolClasses::create($this->shop->id, 'BS Computer Science', ['Fall 2026']);
        SchoolClasses::setMode($this->bscs, AcademicMode::Semester);
        $this->intake = $this->bscs->sections()->firstOrFail();

        // Ayesha joins Ali's family (the Khans); Bilal is a family of his own.
        $this->ayesha = $this->admit('Ayesha', $this->intake, ['customer_id' => $this->khan->id]);
        $this->bilal = $this->admit('Bilal', $this->intake, ['name' => 'Nadeem Akhtar', 'phone' => '03111234567']);

        $this->cs101 = Subjects::save($this->shop->id, ['name' => 'Programming', 'code' => 'CS-101', 'credit_hours' => 4]);
        $this->math101 = Subjects::save($this->shop->id, ['name' => 'Calculus', 'code' => 'MTH-101', 'credit_hours' => 3]);
        $this->eng101 = Subjects::save($this->shop->id, ['name' => 'Communication Skills', 'code' => 'ENG-101', 'credit_hours' => 3]);

        $this->fall = Semesters::save($this->shop->id, ['name' => 'Fall 2026', 'starts_on' => '2026-09-01', 'ends_on' => '2027-01-31']);
        $this->spring = Semesters::save($this->shop->id, ['name' => 'Spring 2027', 'starts_on' => '2027-02-15', 'ends_on' => '2027-06-30']);

        $this->creditFee = FeeHeads::save($this->shop->id, ['name' => 'Tuition per credit hour', 'frequency' => FeeFrequency::PerSemester->value, 'per_credit_hour' => true]);
        $this->semesterFee = FeeHeads::save($this->shop->id, ['name' => 'Semester charges', 'frequency' => FeeFrequency::PerSemester->value]);
        FeeHeads::setClassFees($this->bscs, [$this->creditFee->id => 2500, $this->semesterFee->id => 5000]);
    }

    protected function marks(Semester $semester, Subject $subject, array $byStudent): void
    {
        $ids = CourseRegistration::where('semester_id', $semester->id)->where('subject_id', $subject->id)->get()->keyBy('student_id');
        CourseRegistrations::saveMarks($semester, $subject, collect($byStudent)->mapWithKeys(fn ($m, $sid) => [$ids[$sid]->id => $m])->all(), $this->owner->id);
    }

    public function test_annual_classes_keep_their_monthly_vouchers_and_semester_students_are_left_off_them(): void
    {
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);

        $khan = FeeVoucher::where('customer_id', $this->khan->id)->firstOrFail();
        $this->assertNull($khan->semester_id);
        $this->assertSame([$this->ali->id, $this->sara->id], $khan->items()->pluck('student_id')->unique()->sort()->values()->all());
        $this->assertSame(6500.0, $khan->total());
        $this->assertSame('November 2026', $khan->periodLabel());
        // Bilal's family has only a semester student: no monthly voucher at all.
        $this->assertFalse(FeeVoucher::where('customer_id', $this->bilal->customer_id)->exists());
    }

    public function test_only_a_college_runs_classes_in_semesters_and_one_with_courses_stays(): void
    {
        CourseRegistrations::setCourses($this->fall, $this->ayesha, [$this->cs101->id], $this->owner->id);

        try {
            SchoolClasses::setMode($this->bscs->fresh(), AcademicMode::Annual);
            $this->fail('A class with courses went back to annual.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('academicMode', $e->errors());
        }

        $this->shop->update(['business_category' => 'school']);
        $this->expectException(ValidationException::class);
        SchoolClasses::setMode($this->class5->fresh(), AcademicMode::Semester);
    }

    public function test_an_annual_student_and_a_course_without_credit_hours_cannot_register(): void
    {
        $noCredits = Subjects::save($this->shop->id, ['name' => 'Seminar', 'code' => 'SEM-1', 'credit_hours' => '']);

        try {
            CourseRegistrations::setCourses($this->fall, $this->ali, [$this->cs101->id], $this->owner->id);
            $this->fail('An annual student registered a course.');
        } catch (ValidationException) {
        }

        $this->expectException(ValidationException::class);
        CourseRegistrations::setCourses($this->fall, $this->ayesha, [$noCredits->id], $this->owner->id);
    }

    public function test_gpa_cgpa_and_the_better_attempt_of_a_repeat_counts(): void
    {
        CourseRegistrations::registerSection($this->fall, $this->intake, [$this->cs101->id, $this->math101->id, $this->eng101->id], $this->owner->id);
        $this->marks($this->fall, $this->cs101, [$this->ayesha->id => 88, $this->bilal->id => 72]);
        $this->marks($this->fall, $this->math101, [$this->ayesha->id => 45, $this->bilal->id => 65]);
        $this->marks($this->fall, $this->eng101, [$this->ayesha->id => 76]);
        $this->assertSame(1, Semesters::publish($this->fall, $this->owner->id), 'Bilal has no English marks: incomplete');

        // Ayesha: A (4.0 x 4) + F (0 x 3) + B+ (3.3 x 3) = 25.9 / 10.
        $fall = AcademicRecord::forStudent($this->ayesha);
        $this->assertSame(2.59, $fall['cgpa']);
        $this->assertSame(10.0, $fall['attempted']);
        $this->assertSame(7.0, $fall['earned']);
        // Bilal: B (3.0 x 4) + C+ (2.3 x 3) = 18.9 / 7; English is I, out of GPA.
        $this->assertSame(2.7, AcademicRecord::forStudent($this->bilal)['cgpa']);
        $this->assertSame('I', CourseRegistration::where('student_id', $this->bilal->id)->where('subject_id', $this->eng101->id)->value('grade'));

        // Spring: Ayesha repeats Calculus and gets a B-; the F stops counting.
        CourseRegistrations::setCourses($this->spring, $this->ayesha, [$this->math101->id], $this->owner->id);
        $repeat = CourseRegistration::where('semester_id', $this->spring->id)->where('student_id', $this->ayesha->id)->firstOrFail();
        $this->assertTrue($repeat->is_repeat);
        $this->marks($this->spring, $this->math101, [$this->ayesha->id => 69]);

        $this->assertSame(2.59, AcademicRecord::forStudent($this->ayesha)['cgpa'], 'An open semester does not count yet');
        Semesters::publish($this->spring, $this->owner->id);

        $record = AcademicRecord::forStudent($this->ayesha);
        $this->assertSame(2.7, $record['semesters'][1]['gpa']);
        // (16 + 8.1 + 9.9) / 10: the B- replaces the F in CGPA.
        $this->assertSame(3.4, $record['cgpa']);
        $this->assertSame(10.0, $record['earned']);
        $old = collect($record['semesters'][0]['courses'])->first(fn ($c) => $c['row']->subject_id === $this->math101->id);
        $this->assertTrue($old['superseded']);
        // The fall semester's own GPA is as it was.
        $this->assertSame(2.59, $record['semesters'][0]['gpa']);

        $html = view('pdf.transcript', app(TranscriptPdfService::class)->viewData($this->ayesha))->render();
        $this->assertStringContainsString('CS-101', $html);
        $this->assertStringContainsString('not counted: repeated', $html);
        $this->assertStringContainsString('3.40', $html);
        $this->get(route('students.transcript', $this->ayesha))->assertOk()->assertDownload('transcript-'.$this->ayesha->admission_no.'.pdf');
    }

    public function test_withdrawn_courses_are_w_and_out_of_gpa_and_published_semesters_are_locked(): void
    {
        CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id, $this->math101->id], $this->owner->id);
        $this->marks($this->fall, $this->cs101, [$this->bilal->id => 90]);
        $this->marks($this->fall, $this->math101, [$this->bilal->id => 30]);

        try {
            CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id], $this->owner->id);
            $this->fail('A course with marks was removed.');
        } catch (ValidationException) {
        }

        $math = CourseRegistration::where('subject_id', $this->math101->id)->where('student_id', $this->bilal->id)->firstOrFail();
        CourseRegistrations::setWithdrawn($math, true);
        Semesters::publish($this->fall, $this->owner->id);

        $this->assertSame(4.0, AcademicRecord::forStudent($this->bilal)['cgpa']);
        $this->assertSame('W', $math->fresh()->gradeLabel());

        $this->expectException(ValidationException::class);
        CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id, $this->eng101->id], $this->owner->id);
    }

    public function test_a_changed_grade_point_table_grades_open_semesters_on_publishing(): void
    {
        CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id], $this->owner->id);
        $this->marks($this->fall, $this->cs101, [$this->bilal->id => 82]);
        $this->assertSame('A-', CourseRegistration::where('student_id', $this->bilal->id)->value('grade'));

        GradePoints::save($this->shop, [['min' => 80, 'grade' => 'A', 'points' => 4], ['min' => 0, 'grade' => 'F', 'points' => 0]]);
        Semesters::publish($this->fall, $this->owner->id);
        $this->assertSame('A', CourseRegistration::where('student_id', $this->bilal->id)->value('grade'));

        $this->expectException(ValidationException::class);
        GradePoints::save($this->shop->fresh(), [['min' => 50, 'grade' => 'P', 'points' => 2]]);
    }

    public function test_semester_fees_per_credit_hour_and_changes_after_issue(): void
    {
        CourseRegistrations::registerSection($this->fall, $this->intake, [$this->cs101->id, $this->math101->id], $this->owner->id);
        $result = SemesterFees::generate($this->fall, null, '2026-09-01', '2026-09-15', $this->owner->id);
        $this->assertSame(2, $result['issued']);

        // 7 credit hours x 2,500 + 5,000 semester charges.
        $bilals = FeeVoucher::where('customer_id', $this->bilal->customer_id)->firstOrFail();
        $this->assertSame($this->fall->id, $bilals->semester_id);
        $this->assertSame(22500.0, $bilals->total());
        $this->assertSame('Fall 2026', $bilals->periodLabel());
        $this->assertTrue($bilals->items()->where('product_name', 'like', '%7 credit hrs%')->exists());

        // The Khans' semester voucher bills only Ayesha; Ali and Sara stay on monthly vouchers.
        $khans = FeeVoucher::where('customer_id', $this->khan->id)->where('semester_id', $this->fall->id)->firstOrFail();
        $this->assertSame([$this->ayesha->id], $khans->items()->pluck('student_id')->unique()->values()->all());
        $this->assertSame(0, SemesterFees::generate($this->fall, null, '2026-09-02', '2026-09-15', $this->owner->id)['issued']);

        // Unpaid: adding a course reissues the voucher with 10 credit hours.
        CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id, $this->math101->id, $this->eng101->id], $this->owner->id);
        $this->assertSame(3, CourseRegistration::where('student_id', $this->bilal->id)->count());
        $this->assertTrue($bilals->fresh()->isCancelled());
        $reissued = FeeVoucher::where('replaces_voucher_id', $bilals->id)->firstOrFail();
        $this->assertSame(30000.0, $reissued->total());
        $this->assertSame($this->fall->id, $reissued->semester_id);

        // Paid: an added course becomes a charge on the next voucher.
        CustomerPayments::receiveAtCounter($this->khan, 1000, 'cash', null, $this->owner->id);
        CourseRegistrations::setCourses($this->fall, $this->ayesha, [$this->cs101->id, $this->math101->id, $this->eng101->id], $this->owner->id);
        $this->assertFalse($khans->fresh()->isCancelled());
        $charge = FeeCharge::where('customer_id', $this->khan->id)->where('status', FeeChargeStatus::Pending->value)->firstOrFail();
        $this->assertSame(7500.0, (float) $charge->amount);
        $this->assertStringContainsString('3 credit hrs added', $charge->description);
    }

    public function test_a_students_concession_comes_off_semester_fees_that_allow_it(): void
    {
        FeeHeads::save($this->shop->id, ['name' => 'Tuition per credit hour', 'frequency' => FeeFrequency::PerSemester->value, 'per_credit_hour' => true,
            'concession_applies' => true], $this->creditFee);
        $this->bilal->update(['concession_percent' => 50]);
        CourseRegistrations::setCourses($this->fall, $this->bilal, [$this->cs101->id], $this->owner->id);
        SemesterFees::generate($this->fall, null, '2026-09-01', '2026-09-15', $this->owner->id);

        // 4 x 2,500 = 10,000 less half, plus 5,000 semester charges (no concession on those).
        $this->assertSame(10000.0, FeeVoucher::where('customer_id', $this->bilal->customer_id)->firstOrFail()->total());
    }

    public function test_a_school_cannot_add_semester_fees(): void
    {
        $this->shop->update(['business_category' => 'school']);
        $this->expectException(ValidationException::class);
        FeeHeads::save($this->shop->id, ['name' => 'Per semester', 'frequency' => FeeFrequency::PerSemester->value]);
    }

    public function test_the_screens(): void
    {
        $this->get(route('semesters.index'))->assertOk()->assertSee('Fall 2026')->assertSee('Grade points');
        $this->get(route('semesters.show', $this->fall))->assertOk()->assertSee('Register the section');

        Volt::test('semesters.courses', ['semester' => $this->fall])
            ->set('bulkCourses', [(string) $this->cs101->id, (string) $this->eng101->id])->call('registerSection')->assertHasNoErrors();
        $this->assertSame(4, CourseRegistration::where('semester_id', $this->fall->id)->count());

        $row = CourseRegistration::where('student_id', $this->bilal->id)->where('subject_id', $this->cs101->id)->firstOrFail();
        Volt::test('semesters.marks', ['semester' => $this->fall])->set('subjectId', (string) $this->cs101->id)
            ->set('marks.'.$row->id, '101')->call('save')->assertHasErrors('marks.'.$row->id)
            ->set('marks.'.$row->id, '77')->call('save')->assertHasNoErrors();
        $this->assertSame('B+', $row->fresh()->grade);

        Volt::test('semesters.show', ['semester' => $this->fall])->call('publish');
        $this->assertTrue($this->fall->fresh()->isPublished());
        Volt::test('semesters.results', ['semester' => $this->fall->fresh()])->assertSee('3.30')->assertSee('Transcript');
        Volt::test('semesters.fees', ['semester' => $this->fall])->assertSee('Issue vouchers')->assertSee('2 families to bill');

        $this->get(route('students.show', $this->bilal))->assertOk()->assertSee('data-academic-record', false)->assertSee('CS-101 Programming');
        $this->get(route('students.show', $this->ali))->assertOk()->assertDontSee('data-academic-record', false);
        $this->get(route('classes.index'))->assertOk()->assertSee('Semesters &amp; GPA', false);
        $this->get(route('fee-setup.index'))->assertOk()->assertSee('Tuition per credit hour (per credit hr)');

        Volt::test('classes.index')->call('setMode', $this->class6->id, AcademicMode::Semester->value);
        $this->assertTrue($this->class6->fresh()->inSemesters());
    }

    public function test_a_limited_teacher_marks_only_the_courses_they_teach(): void
    {
        CourseRegistrations::registerSection($this->fall, $this->intake, [$this->cs101->id, $this->math101->id], $this->owner->id);
        $teacher = $this->teacher(['exams'], []);
        $employee = Employee::where('user_id', $teacher->id)->firstOrFail();
        Subjects::setForSection($this->intake, [$this->cs101->id => ['on' => true, 'employee_id' => (string) $employee->id, 'share_percent' => '']]);

        $this->actingAs($teacher);
        Volt::test('semesters.marks', ['semester' => $this->fall])->set('subjectId', (string) $this->math101->id)->assertSee('No one to mark')
            ->set('subjectId', (string) $this->cs101->id)->assertSee('Ayesha')->assertSee('Bilal');
        Volt::test('semesters.show', ['semester' => $this->fall])->call('publish')->assertForbidden();
    }

    public function test_non_colleges_have_no_semesters(): void
    {
        $this->shop->update(['business_category' => 'school']);
        $this->owner->setRelation('shop', $this->shop->fresh());
        $this->get(route('semesters.index'))->assertNotFound();
    }
}
