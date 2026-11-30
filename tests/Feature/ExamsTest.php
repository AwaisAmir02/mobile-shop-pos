<?php

namespace Tests\Feature;

use App\Actions\Exams;
use App\Actions\GradingScales;
use App\Actions\SchoolAlerts;
use App\Actions\Subjects;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\NotificationType;
use App\Models\CustomerNotification;
use App\Models\Exam;
use App\Models\ExamPaper;
use App\Models\ExamResultNotice;
use App\Models\ShopChannelConnection;
use App\Models\Subject;
use App\ReportQueries\ExamResults;
use App\Services\ReportCardPdfService;
use App\Services\WhatsApp\CustomerNotifications;
use App\Services\WhatsApp\TemplateLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/**
 * Exams and report cards (Education P2): marks per paper, the grading scale
 * (a class may use its own), pass marks (failing one paper fails the result),
 * positions within the section ("1, 1, 3", fails unranked), teachers marking
 * only their own subjects, and the result sent to parents on WhatsApp,
 * automatically only on plans with the feature.
 */
class ExamsTest extends TestCase
{
    use EducationFixtures, RefreshDatabase, WhatsAppFixtures;

    protected Exam $exam;

    protected ExamPaper $english;

    protected ExamPaper $maths;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool('school', ['whatsapp_messaging_enabled' => true]);
        $this->exam = Exams::create($this->shop->id, 'Mid-term 2026', '2026-11-05');
        $this->english = Exams::addPaper($this->exam, $this->class5->id, null, $this->subject('English')->id, 100);
        $this->maths = Exams::addPaper($this->exam, $this->class5->id, null, $this->subject('Mathematics')->id, 50);
    }

    protected function subject(string $name): Subject
    {
        return Subject::where('name', $name)->firstOrFail();
    }

    /** @param  array<int, mixed>  $marks  student id => marks */
    protected function mark(ExamPaper $paper, array $marks, $section = null): void
    {
        Exams::saveMarks($paper, $section ?? $this->fiveA, $marks, $this->owner);
    }

    public function test_a_new_school_has_subjects_and_the_standard_scale_and_the_pass_mark_defaults_to_33_percent(): void
    {
        $this->assertContains('Islamiat', Subject::pluck('name')->all());
        $this->assertSame('E', GradingScales::for($this->shop->id, $this->class5)->gradeFor(33)['grade']);
        $this->assertSame('33.00', (string) $this->english->pass_marks);
        $this->assertSame('16.50', (string) $this->maths->pass_marks, '33% of 50');
    }

    public function test_positions_are_within_the_section_ties_share_a_place_and_a_fail_is_not_ranked(): void
    {
        $zara = $this->admit('Zara', $this->fiveA, ['name' => 'Asif', 'phone' => '03011111111']);
        $omar = $this->admit('Omar', $this->fiveA, ['name' => 'Bilal', 'phone' => '03022222222']);
        $noor = $this->admit('Noor', $this->fiveA, ['name' => 'Kamran', 'phone' => '03033333333']);
        // Ali 120/150, Zara 120/150, Omar 105/150, Noor fails Maths (10 of 50, pass 16.5) though her total is highest.
        $this->mark($this->english, [$this->ali->id => 80, $zara->id => 85, $omar->id => 70, $noor->id => 99]);
        $this->mark($this->maths, [$this->ali->id => 40, $zara->id => 35, $omar->id => 35, $noor->id => 10]);
        // Hamza is in 5-B: his section is ranked on its own.
        $this->mark($this->english, [$this->hamza->id => 50], $this->fiveB);
        $this->mark($this->maths, [$this->hamza->id => 20], $this->fiveB);

        $results = new ExamResults($this->exam);
        $rows = $results->forSection($this->fiveA)->mapWithKeys(fn ($r) => [$r['student']->name => [$r['position'], $r['percent'], $r['passed'], $r['grade']]])->all();

        $this->assertSame([
            'Ali' => [1, 80.0, true, 'A+'],
            'Zara' => [1, 80.0, true, 'A+'],
            'Omar' => [3, 70.0, true, 'A'],
            'Noor' => [null, 72.67, false, 'F'],
        ], $rows);
        $this->assertSame(1, $results->forStudent($this->hamza)['position']);
        $this->assertSame('not ranked', Exams::positionLabel($results->forStudent($noor)));
        $this->assertSame('3rd', Exams::positionLabel($results->forStudent($omar)));
    }

    public function test_absent_fails_the_paper_and_unmarked_papers_leave_the_result_incomplete(): void
    {
        $this->mark($this->english, [$this->ali->id => 'A']);
        $this->mark($this->maths, [$this->ali->id => 45]);
        $ali = (new ExamResults($this->exam))->forStudent($this->ali);
        $this->assertFalse($ali['passed']);
        $this->assertSame([true, false], [collect($ali['papers'])->first()['absent'], collect($ali['papers'])->first()['passed']]);

        $this->mark($this->english, [$this->ali->id => '']);
        $ali = (new ExamResults($this->exam))->forStudent($this->ali);
        $this->assertFalse($ali['complete']);
        $this->assertSame('Marks not complete', $ali['remark']);
    }

    public function test_a_class_can_use_its_own_scale(): void
    {
        $primary = GradingScales::save($this->shop->id, 'Primary', [['min' => 90, 'grade' => 'Star'], ['min' => 0, 'grade' => 'Try again']], false);
        GradingScales::setForClass($this->class5, $primary->id);
        $this->mark($this->english, [$this->ali->id => 95]);
        $this->mark($this->maths, [$this->ali->id => 46]);

        $this->assertSame('Star', (new ExamResults($this->exam))->forStudent($this->ali->fresh())['grade']);
        $this->assertSame('A+', GradingScales::for($this->shop->id, $this->class6)->gradeFor(95)['grade'], 'Other classes keep the default');
    }

    public function test_marks_above_the_total_are_refused_and_a_published_exam_is_closed_until_reopened(): void
    {
        try {
            $this->mark($this->maths, [$this->ali->id => 51]);
            $this->fail('Marks above the total were taken.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('marks.'.$this->ali->id, $e->errors());
        }

        Exams::publish($this->exam, $this->owner->id);
        $this->expectException(ValidationException::class);
        $this->mark($this->maths, [$this->ali->id => 30]);
    }

    public function test_a_subject_teacher_marks_only_their_subject_and_sees_that_sections_attendance(): void
    {
        $teacher = $this->teacher(['exams', 'student-attendance']);
        $employee = \App\Models\Employee::where('user_id', $teacher->id)->firstOrFail();
        Subjects::setForSection($this->fiveB, [$this->subject('English')->id => ['employee_id' => $employee->id]]);

        // Not their class teacher, but they teach English in 5-B: they see 5-B's register, only 5-B's.
        $this->assertSame([$this->fiveB->id], \App\Support\ClassScope::sectionIdsFor($teacher->fresh()));

        Exams::saveMarks($this->english, $this->fiveB, [$this->hamza->id => 60], $teacher->fresh());
        $this->assertSame('60.00', (string) $this->english->marks()->first()->marks);

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        Exams::saveMarks($this->maths, $this->fiveB, [$this->hamza->id => 30], $teacher->fresh());
    }

    public function test_the_screens_marks_and_results_and_report_cards(): void
    {
        Livewire::test('exams.show', ['exam' => $this->exam])
            ->assertSee('English · Class 5 - A')
            ->set('marks.'.$this->ali->id, '77')
            ->call('saveMarks')->assertHasNoErrors();
        $this->mark($this->maths, [$this->ali->id => 40]);

        Livewire::test('exams.show', ['exam' => $this->exam])->call('publish')->assertSet('tab', 'results')
            ->assertSee('Ali')->assertSee('117 / 150');
        $this->assertTrue($this->exam->fresh()->isPublished());

        $pdf = app(ReportCardPdfService::class)->render($this->exam->fresh(), $this->ali->fresh());
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->get(route('exams.index'))->assertOk()->assertSee('Mid-term 2026')->assertSee('Standard (default)');
    }

    public function test_results_are_sent_by_the_button_and_only_automatically_on_plans_with_the_feature(): void
    {
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'School WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();
        $this->mark($this->english, [$this->ali->id => 80]);
        $this->mark($this->maths, [$this->ali->id => 40]);
        Exams::publish($this->exam, $this->owner->id);
        $send = fn () => SchoolAlerts::sendDue(app(CustomerNotifications::class))['results'];

        $this->assertSame(0, $send(), 'Not on a plan with automatic results');

        $this->shop->update(['result_alerts_enabled' => true]);
        $this->assertSame(1, $send());
        $this->assertSame(0, $send(), 'Once per child per exam');
        $sent = collect($this->sentBodies())->last();
        $this->assertSame('hok_exam_result_v1', $sent['template']['name']);
        $this->assertSame(['Imran Khan', 'Ali', 'Mid-term 2026', '120', '150', '80', '1st'], array_slice(array_column($sent['template']['components'][0]['parameters'], 'text'), 0, 7));
        $this->assertSame(NotificationType::ExamResult, CustomerNotification::latest('id')->first()->type);

        // The button sends anyone not sent yet, on any plan.
        $this->shop->update(['result_alerts_enabled' => false]);
        Exams::reopen($this->exam->fresh());
        $this->mark($this->english, [$this->hamza->id => 50], $this->fiveB);
        $this->mark($this->maths, [$this->hamza->id => 20], $this->fiveB);
        Exams::publish($this->exam->fresh(), $this->owner->id);
        $this->assertSame(['sent' => 1, 'failed' => 0], Exams::sendResults($this->exam->fresh(), app(CustomerNotifications::class)));
        $this->assertSame(2, ExamResultNotice::count());
    }

    public function test_the_result_template_and_the_manual_text_match(): void
    {
        $payload = TemplateLibrary::createPayload('exam_result', 'en');
        $this->assertSame('hok_exam_result_v1', $payload['name']);
        preg_match_all('/\{\{\d\}\}/', TemplateLibrary::definition('exam_result')['body']['ur'], $m);
        $this->assertCount(8, array_unique($m[0]));

        $this->mark($this->english, [$this->ali->id => 80]);
        $this->mark($this->maths, [$this->ali->id => 40]);
        $this->assertSame("Ali's Mid-term 2026 result: 120/150 (80%), position 1st. Report card: https://x.test/k/1", Exams::resultText($this->exam, $this->ali, 'https://x.test/k/1'));
    }

    public function test_the_feature_is_a_plan_feature_listed_with_the_others(): void
    {
        $this->assertTrue(\App\Enums\FeatureKey::ResultAlerts->planControlled());
        $this->assertSame('result_alerts_enabled', \App\Enums\FeatureKey::ResultAlerts->column());
        $this->assertFalse($this->shop->fresh()->result_alerts_enabled);
    }
}
