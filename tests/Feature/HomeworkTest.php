<?php

namespace Tests\Feature;

use App\Actions\Homework;
use App\Actions\Subjects;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\NotificationType;
use App\Models\CustomerNotification;
use App\Models\Employee;
use App\Models\HomeworkEntry;
use App\Models\HomeworkNotice;
use App\Models\ShopChannelConnection;
use App\Models\Subject;
use App\Services\WhatsApp\CustomerNotifications;
use App\Services\WhatsApp\TemplateLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/**
 * The homework diary: a day's homework per section and subject, teachers
 * limited to their own subjects (a class teacher writes them all), the diary
 * sent once per child per day on WhatsApp, and parents reading it on the
 * family link once they have opened it with the code.
 */
class HomeworkTest extends TestCase
{
    use EducationFixtures, RefreshDatabase, WhatsAppFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('school', ['whatsapp_messaging_enabled' => true, 'school_alerts_enabled' => true]);
    }

    protected function subject(string $name): Subject
    {
        return Subject::where('name', $name)->firstOrFail();
    }

    protected function write(array $fields, $user = null): HomeworkEntry
    {
        return Homework::save(null, $this->shop, $user ?? $this->owner, $fields + ['class_section_id' => $this->fiveA->id, 'set_on' => '2026-11-10']);
    }

    protected function connect(): void
    {
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'School WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();
    }

    public function test_a_day_is_written_per_subject_and_nothing_due_before_it_is_set(): void
    {
        $this->write(['subject_id' => $this->subject('Mathematics')->id, 'work' => 'Exercise 4.2, Q1 to Q5', 'due_on' => '2026-11-11']);
        $this->write(['subject_id' => null, 'work' => 'Bring a chart paper']);

        $day = Homework::day($this->fiveA->id, '2026-11-10');
        $this->assertSame(['General', 'Mathematics'], $day->map->subjectLabel()->all());
        $this->assertSame('General and Mathematics', Homework::subjectsText($day));

        $this->expectException(ValidationException::class);
        $this->write(['work' => 'Late', 'due_on' => '2026-11-09']);
    }

    public function test_a_teacher_writes_only_their_subjects_unless_they_are_the_class_teacher(): void
    {
        $teacher = $this->teacher(['homework']);
        $employee = Employee::where('user_id', $teacher->id)->firstOrFail();
        Subjects::setForSection($this->fiveA, [$this->subject('English')->id => ['employee_id' => $employee->id], $this->subject('Mathematics')->id => []]);

        $this->write(['subject_id' => $this->subject('English')->id, 'work' => 'Read page 12'], $teacher->fresh());

        try {
            $this->write(['subject_id' => $this->subject('Mathematics')->id, 'work' => 'Table of 7'], $teacher->fresh());
            $this->fail('Not their subject');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('subject_id', $e->errors());
        }

        try {
            Homework::save(null, $this->shop, $teacher->fresh(), ['class_section_id' => $this->fiveB->id, 'set_on' => '2026-11-10', 'work' => 'x']);
            $this->fail('Not their class');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('class_section_id', $e->errors());
        }

        $classTeacher = $this->teacher(['homework'], [$this->fiveA]);
        $this->write(['subject_id' => $this->subject('Mathematics')->id, 'work' => 'Table of 7'], $classTeacher->fresh());
        $this->assertSame(2, HomeworkEntry::count());
    }

    public function test_the_diary_is_sent_once_per_child_per_day_on_the_template(): void
    {
        $this->connect();
        $this->write(['subject_id' => $this->subject('Mathematics')->id, 'work' => 'Exercise 4.2']);
        $this->write(['subject_id' => $this->subject('English')->id, 'work' => 'Read page 12']);

        $this->assertSame(['sent' => 1, 'failed' => 0, 'skipped' => 0], Homework::send($this->fiveA, '2026-11-10', app(CustomerNotifications::class)));
        $sent = collect($this->sentBodies())->last();
        $this->assertSame(TemplateLibrary::name('homework_diary'), $sent['template']['name']);
        // The subjects in the school's order, as on the screen.
        $this->assertSame(['Imran Khan', 'Ali', 'Tue 10 Nov', Homework::subjectsText(Homework::day($this->fiveA->id, '2026-11-10'))],
            array_slice(array_column($sent['template']['components'][0]['parameters'], 'text'), 0, 4));
        $this->assertSame(NotificationType::HomeworkDiary, CustomerNotification::latest('id')->first()->type);
        $this->assertNotNull(HomeworkEntry::first()->notified_at);

        $this->assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 1], Homework::send($this->fiveA, '2026-11-10', app(CustomerNotifications::class)));
        $this->assertSame(1, HomeworkNotice::count());
    }

    public function test_sending_needs_school_alerts_and_a_written_day(): void
    {
        try {
            Homework::send($this->fiveA, '2026-11-10', app(CustomerNotifications::class));
            $this->fail('Nothing written');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Write the day', $e->errors()['send'][0]);
        }

        $this->shop->update(['school_alerts_enabled' => false]);
        $this->write(['work' => 'Read']);
        $this->expectException(ValidationException::class);
        Homework::send($this->fiveA, '2026-11-10', app(CustomerNotifications::class));
    }

    public function test_parents_read_the_last_week_for_each_child_and_the_screen_works(): void
    {
        $this->write(['subject_id' => $this->subject('Mathematics')->id, 'work' => 'Exercise 4.2', 'note' => 'Use a pencil']);
        $this->write(['work' => 'Old work', 'set_on' => '2026-10-20']);

        $diary = Homework::forParent($this->ali);
        $this->assertSame(['2026-11-10'], $diary->keys()->all());
        $this->assertTrue(Homework::forParent($this->sara)->isEmpty());

        Livewire::test('homework.index')
            ->set('section', (string) $this->fiveA->id)
            ->assertSee('Exercise 4.2')
            ->assertDontSee('Old work');
        $this->get(route('homework.index'))->assertOk()->assertSee('Homework Diary');
    }

    public function test_a_shop_without_the_tool_does_not_get_the_screen(): void
    {
        $this->shop->update(['business_category' => 'kiryana']);
        $this->owner->unsetRelation('shop');
        $this->get(route('homework.index'))->assertNotFound();
    }
}
