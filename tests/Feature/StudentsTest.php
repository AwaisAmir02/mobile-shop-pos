<?php

namespace Tests\Feature;

use App\Actions\SchoolClasses;
use App\Actions\Students;
use App\Enums\StudentStatus;
use App\Models\Customer;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentEnrollment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/** Students and families, classes and teachers, and what a teacher limited to their own classes sees. */
class StudentsTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    public function test_admission_numbers_and_families_by_phone(): void
    {
        $this->assertSame(['ADM-0001', 'ADM-0002', 'ADM-0003'], [$this->ali->admission_no, $this->sara->admission_no, $this->hamza->admission_no]);
        $this->assertSame($this->khan->id, $this->sara->customer_id);

        // A "new family" with a phone already on file joins that family.
        $zara = $this->admit('Zara', $this->fiveA, ['name' => 'Mrs Khan', 'phone' => '0300-1234567']);
        $this->assertSame($this->khan->id, $zara->customer_id);
        $this->assertSame(2, Customer::count());

        $this->expectException(ValidationException::class);
        $this->admit('Noor', $this->fiveA, ['name' => 'No phone', 'phone' => '']);
    }

    public function test_no_b_form_cnic_or_medical_fields_on_a_student(): void
    {
        $columns = \Illuminate\Support\Facades\Schema::getColumnListing('students');

        foreach (['cnic', 'b_form', 'bform', 'medical', 'notes', 'blood_group'] as $field) {
            $this->assertNotContains($field, $columns);
        }
    }

    public function test_promotion_moves_a_section_and_keeps_the_history(): void
    {
        $this->assertSame(1, Students::promote($this->shop->id, $this->fiveA->id, $this->six->id, '2027-04-01'));
        $this->assertSame($this->six->id, $this->ali->fresh()->class_section_id);
        $this->assertSame([[$this->fiveA->id, '2027-04-01'], [$this->six->id, null]], StudentEnrollment::where('student_id', $this->ali->id)->orderBy('id')->get()->map(fn ($e) => [$e->class_section_id, $e->to_date?->toDateString()])->all());
    }

    public function test_leaving_deletes_the_photo_and_erasing_clears_personal_details_but_keeps_the_bills(): void
    {
        Storage::fake('local');
        Students::update($this->ali, ['name' => 'Ali', 'class_section_id' => $this->fiveA->id, 'admitted_on' => '2026-04-01', 'date_of_birth' => '2016-05-01', 'gender' => 'male', 'photo' => UploadedFile::fake()->image('ali.jpg')]);
        $path = $this->ali->fresh()->photo_path;
        Storage::disk('local')->assertExists($path);
        $this->assertStringStartsWith('students/'.$this->shop->id.'/', $path);

        \App\Actions\FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        StudentAttendance::create(['shop_id' => $this->shop->id, 'student_id' => $this->ali->id, 'class_section_id' => $this->fiveA->id, 'date' => '2026-11-09', 'status' => 'absent']);

        try {
            Students::erase($this->ali->fresh());
            $this->fail('A student still studying was erased.');
        } catch (ValidationException) {
        }

        Students::markLeft($this->ali->fresh(), '2026-11-15', 'Moved city');
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(StudentStatus::Left, $this->ali->fresh()->status);

        Students::erase($this->ali->fresh());
        $ali = $this->ali->fresh();
        $this->assertSame('Former student ADM-0001', $ali->name);
        $this->assertNull($ali->date_of_birth);
        $this->assertNull($ali->gender);
        $this->assertNull($ali->left_reason);
        $this->assertSame(0, StudentAttendance::where('student_id', $ali->id)->count());
        $this->assertSame(6500.0, \App\Models\FeeVoucher::firstWhere('customer_id', $this->khan->id)->total());
    }

    public function test_the_photo_is_private_to_staff_who_may_see_the_student(): void
    {
        Storage::fake('local');
        Students::update($this->ali, ['name' => 'Ali', 'class_section_id' => $this->fiveA->id, 'admitted_on' => '2026-04-01', 'photo' => UploadedFile::fake()->image('ali.jpg')]);

        $this->get(route('students.photo', $this->ali))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->teacher(['students'], [$this->six]))->get(route('students.photo', $this->ali))->assertNotFound();
        auth()->logout();
        $this->get(route('students.photo', $this->ali))->assertRedirect();
    }

    public function test_a_teacher_limited_to_own_classes_sees_only_theirs(): void
    {
        $teacher = $this->teacher(['students'], [$this->fiveA]);
        $this->actingAs($teacher);

        $this->get(route('students.index'))->assertOk()->assertSee('Ali')->assertDontSee('Hamza')->assertDontSee('Sara');
        $this->get(route('families.show', $this->butt))->assertNotFound();
        $this->get(route('families.show', $this->khan))->assertOk();
        $this->get(route('classes.index'))->assertOk()->assertSee('Class 5 - A')->assertDontSee('Class 5 - B');
        Livewire::test('classes.index')->call('openCreate')->assertForbidden();
        Livewire::test('students.index')->call('openEdit', $this->hamza->id)->assertNotFound();

        // No sections assigned: nothing, never everything.
        $this->actingAs($this->teacher(['students']));
        $this->get(route('students.index'))->assertOk()->assertSee('No classes are assigned to you yet')->assertDontSee('Ali');

        // The same role without the limit sees the whole school.
        $this->actingAs($this->teacher(['students'], [], ownClassesOnly: false));
        $this->get(route('students.index'))->assertOk()->assertSee('Hamza')->assertSee('Sara');
    }

    public function test_the_screens_admit_a_sibling_and_manage_classes(): void
    {
        Livewire::test('students.index')
            ->call('openCreate', $this->khan->id)
            ->set('name', 'Zara')->set('classSectionId', (string) $this->fiveB->id)->set('oneOffs', [$this->admission->id])
            ->call('save')->assertHasNoErrors();
        $zara = Student::where('name', 'Zara')->firstOrFail();
        $this->assertSame($this->khan->id, $zara->customer_id);
        $this->assertSame(1, \App\Models\FeeCharge::where('student_id', $zara->id)->count());

        Livewire::test('classes.index')->call('openCreate')->set('className', 'Class 7')->set('sectionNames', 'Red, Blue')->call('saveClass')->assertHasNoErrors();
        $this->assertSame(['Blue', 'Red'], \App\Models\SchoolClass::where('name', 'Class 7')->first()->sections->pluck('name')->all());

        $this->expectException(ValidationException::class);
        SchoolClasses::removeSection($this->fiveB);
    }
}
