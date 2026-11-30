<?php

namespace Tests\Feature;

use App\Actions\Batches;
use App\Actions\Subjects;
use App\Actions\Timetable;
use App\Enums\TimetableSchedule;
use App\Models\Employee;
use App\Models\Subject;
use App\Models\TimetablePeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * The weekly timetable (Education P2): its own grid, not Appointments; a
 * teacher never in two places at once (another section or a batch); an
 * optional Friday bell schedule.
 */
class TimetableTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected Employee $nadia;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
        $this->nadia = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Miss Nadia', 'designation' => 'Teacher', 'rate' => 30000, 'joined_on' => '2026-01-01']);
        Timetable::savePeriods($this->shop->id, TimetableSchedule::Weekday, [
            ['starts_at' => '08:00', 'ends_at' => '08:40'], ['starts_at' => '08:40', 'ends_at' => '09:20'], ['starts_at' => '09:20', 'ends_at' => '09:40', 'is_break' => true],
        ]);
        foreach ([$this->fiveA, $this->fiveB] as $section) {
            Subjects::setForSection($section, [$this->subject('English')->id => ['employee_id' => $this->nadia->id], $this->subject('Urdu')->id => []]);
        }
    }

    protected function subject(string $name): Subject
    {
        return Subject::where('name', $name)->firstOrFail();
    }

    protected function period(int $number, TimetableSchedule $schedule = TimetableSchedule::Weekday): TimetablePeriod
    {
        return TimetablePeriod::where('schedule', $schedule->value)->where('number', $number)->firstOrFail();
    }

    public function test_a_cell_takes_the_subjects_teacher_and_a_teacher_cant_be_in_two_sections_at_once(): void
    {
        $slot = Timetable::place($this->fiveA, 1, $this->period(1)->id, $this->subject('English')->id);
        $this->assertSame($this->nadia->id, $slot->employee_id);

        try {
            Timetable::place($this->fiveB, 1, $this->period(1)->id, $this->subject('English')->id);
            $this->fail('A clash was allowed.');
        } catch (ValidationException $e) {
            $this->assertSame('Miss Nadia already teaches Class 5 - A on Monday 8:00–8:40.', $e->errors()['slot'][0]);
        }

        // Another period, another day, or a subject with no teacher: fine.
        Timetable::place($this->fiveB, 1, $this->period(2)->id, $this->subject('English')->id);
        Timetable::place($this->fiveB, 2, $this->period(1)->id, $this->subject('English')->id);
        Timetable::place($this->fiveB, 1, $this->period(1)->id, $this->subject('Urdu')->id);
        $this->assertSame([], Timetable::clashes($this->shop->id));
        $this->assertCount(3, Timetable::teacherWeek($this->shop->id, $this->nadia->id));
    }

    public function test_breaks_subjects_not_taught_and_batches_at_the_same_time_are_refused(): void
    {
        foreach ([[$this->period(3)->id, 'English', 'That period is a break.'], [$this->period(1)->id, 'Science', 'Add that subject to Class 5 - A first (Classes → Subjects).']] as [$period, $subject, $message]) {
            try {
                Timetable::place($this->fiveA, 1, $period, $this->subject($subject)->id);
                $this->fail('Taken: '.$message);
            } catch (ValidationException $e) {
                $this->assertSame($message, $e->errors()['slot'][0]);
            }
        }

        Batches::save($this->shop->id, ['name' => 'Early English', 'employee_id' => $this->nadia->id, 'monthly_fee' => 1000, 'days' => [3], 'starts_at' => '08:30', 'ends_at' => '09:00']);
        $this->expectExceptionMessage('Miss Nadia already teaches the Early English batch');
        Timetable::place($this->fiveA, 3, $this->period(2)->id, $this->subject('English')->id);
    }

    public function test_friday_can_have_its_own_shorter_periods(): void
    {
        $this->shop->update(['friday_timetable' => true]);
        Timetable::savePeriods($this->shop->id, TimetableSchedule::Friday, [['starts_at' => '08:00', 'ends_at' => '08:30']]);

        Timetable::place($this->fiveA, 5, $this->period(1, TimetableSchedule::Friday)->id, $this->subject('English')->id);
        $this->assertSame(1, \App\Models\TimetableSlot::where('weekday', 5)->count());

        $this->expectExceptionMessage("That period isn't on Friday's bell schedule.");
        Timetable::place($this->fiveB, 5, $this->period(2)->id, $this->subject('English')->id);
    }

    public function test_bell_times_must_be_in_order(): void
    {
        $this->expectException(ValidationException::class);
        Timetable::savePeriods($this->shop->id, TimetableSchedule::Weekday, [['starts_at' => '08:00', 'ends_at' => '08:40'], ['starts_at' => '08:30', 'ends_at' => '09:00']]);
    }

    public function test_the_timetable_screen(): void
    {
        Timetable::place($this->fiveA, 1, $this->period(1)->id, $this->subject('English')->id);

        Livewire::test('timetable.index')->assertSee('Monday')->assertSee('Miss Nadia')
            ->call('place', 1, $this->period(1)->id, (string) $this->subject('Urdu')->id)
            ->call('place', 2, $this->period(1)->id, '');
        $this->assertSame($this->subject('Urdu')->id, \App\Models\TimetableSlot::where('weekday', 1)->value('subject_id'));
        $this->get(route('timetable.index', ['view' => 'teacher', 'teacher' => $this->nadia->id]))->assertOk();
    }
}
