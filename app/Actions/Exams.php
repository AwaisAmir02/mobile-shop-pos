<?php

namespace App\Actions;

use App\Enums\EducationTool;
use App\Enums\ExamStatus;
use App\Enums\FeatureKey;
use App\Enums\StudentStatus;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamResultNotice;
use App\Models\SchoolClass;
use App\Models\Shop;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\ReportQueries\ExamResults;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\ClassScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Exams and tests (Education group P2). An exam has papers: a subject for a
 * whole class (every section sits it), or an academy batch's test. Marks are
 * entered per paper and section while the exam is a draft; a teacher limited
 * to their own classes enters only the subjects they teach there
 * (ClassScope::allowsSubject) or their own batches.
 *
 * Publishing shows the results (ExamResults: grade, pass or fail, position)
 * on the report cards and behind the parent's code on their link, and sends
 * each family its child's result on WhatsApp: automatically (school:alerts)
 * on plans with the Automatic exam results feature, otherwise when the
 * school presses Send results. Either way only through the school's own
 * WhatsApp with school alerts on, once per child per exam; the manual
 * WhatsApp link stays on the results screen.
 *
 * Reopening a published exam (to fix a mark) hides it from parents again;
 * results already sent are not sent twice.
 */
class Exams
{
    public static function create(int $shopId, string $name, ?string $heldOn): Exam
    {
        $data = validator(['name' => $name, 'held_on' => $heldOn], ['name' => ['required', 'string', 'max:80'], 'held_on' => ['nullable', 'date']])->validate();

        $exam = new Exam(['name' => trim($data['name']), 'held_on' => $data['held_on'] ?? null]);
        $exam->shop_id = $shopId;
        $exam->save();

        return $exam;
    }

    public static function rename(Exam $exam, string $name, ?string $heldOn): void
    {
        $data = validator(['name' => $name, 'held_on' => $heldOn], ['name' => ['required', 'string', 'max:80'], 'held_on' => ['nullable', 'date']])->validate();
        $exam->update(['name' => trim($data['name']), 'held_on' => $data['held_on'] ?? null]);
    }

    /** An exam with marks entered stays; one without can go. */
    public static function remove(Exam $exam): void
    {
        if (ExamMark::withoutGlobalScopes()->whereIn('exam_paper_id', $exam->papers()->withoutGlobalScopes()->select('id'))->exists()) {
            throw ValidationException::withMessages(['exam' => 'Marks are entered for '.$exam->name.', so it stays.']);
        }

        $exam->delete();
    }

    /**
     * A paper for a class (all its sections) or a batch. The pass mark
     * defaults to the subject's pass % of the paper's marks.
     */
    public static function addPaper(Exam $exam, ?int $classId, ?int $batchId, ?int $subjectId, mixed $maxMarks, mixed $passMarks = null): ExamPaper
    {
        self::assertDraft($exam);

        if (($classId === null) === ($batchId === null)) {
            throw ValidationException::withMessages(['paperFor' => 'Choose a class or a batch.']);
        }

        if (! is_numeric($maxMarks) || (float) $maxMarks <= 0 || (float) $maxMarks > 1000) {
            throw ValidationException::withMessages(['paperMax' => 'Enter the paper\'s total marks.']);
        }

        if ($batchId !== null) {
            $batch = Batch::withoutGlobalScopes()->where('shop_id', $exam->shop_id)->find($batchId)
                ?? throw ValidationException::withMessages(['paperFor' => 'Choose one of your batches.']);
            $subjectId ??= $batch->subject_id;
        } elseif (! SchoolClass::withoutGlobalScopes()->where('shop_id', $exam->shop_id)->whereKey($classId)->exists()) {
            throw ValidationException::withMessages(['paperFor' => 'Choose one of your classes.']);
        }

        $subject = $subjectId !== null ? Subject::withoutGlobalScopes()->where('shop_id', $exam->shop_id)->find($subjectId) : null;

        if ($subject === null) {
            throw ValidationException::withMessages(['paperSubject' => 'Choose the subject.']);
        }

        $max = round((float) $maxMarks, 2);
        $pass = $passMarks === null || $passMarks === '' ? round($max * (float) $subject->pass_percent / 100, 2) : $passMarks;

        if (! is_numeric($pass) || (float) $pass < 0 || (float) $pass > $max) {
            throw ValidationException::withMessages(['paperPass' => 'The pass mark is between 0 and the paper\'s total.']);
        }

        $exists = ExamPaper::withoutGlobalScopes()->where('exam_id', $exam->id)
            ->when($batchId !== null, fn ($q) => $q->where('batch_id', $batchId), fn ($q) => $q->where('school_class_id', $classId)->where('subject_id', $subject->id))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['paperSubject' => 'That paper is already on this exam.']);
        }

        $paper = new ExamPaper(['exam_id' => $exam->id, 'school_class_id' => $batchId === null ? $classId : null, 'batch_id' => $batchId, 'subject_id' => $subject->id, 'max_marks' => $max, 'pass_marks' => round((float) $pass, 2)]);
        $paper->shop_id = $exam->shop_id;
        $paper->save();

        return $paper;
    }

    public static function removePaper(ExamPaper $paper): void
    {
        self::assertDraft($paper->exam()->withoutGlobalScopes()->firstOrFail());
        $paper->delete();
    }

    /**
     * Who sits a paper: for a class paper, the students of one of its
     * sections; for a batch's test, the batch.
     *
     * @return \Illuminate\Support\Collection<int, Student>
     */
    public static function candidates(ExamPaper $paper, ?ClassSection $section): \Illuminate\Support\Collection
    {
        if ($paper->batch_id !== null) {
            return Batch::withoutGlobalScopes()->findOrFail($paper->batch_id)->students()->withoutGlobalScopes()->where('students.status', StudentStatus::Active->value)->get();
        }

        if ($section === null || $section->school_class_id !== $paper->school_class_id) {
            return collect();
        }

        return $section->students()->withoutGlobalScopes()->get();
    }

    /**
     * Saves marks for a paper: student id => a number, "A" (absent) or blank
     * (not entered yet). Marks above the paper's total are refused.
     *
     * @param  array<int, mixed>  $marks
     */
    public static function saveMarks(ExamPaper $paper, ?ClassSection $section, array $marks, User $by): int
    {
        $exam = $paper->exam()->withoutGlobalScopes()->firstOrFail();
        self::assertDraft($exam);

        if ($paper->batch_id !== null ? ! ClassScope::allowsBatch($by, (int) $paper->batch_id) : ($section === null || ! ClassScope::allowsSubject($by, $section->id, (int) $paper->subject_id))) {
            abort(403);
        }

        $allowed = self::candidates($paper, $section)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $max = (float) $paper->max_marks;
        $clean = [];

        foreach ($marks as $studentId => $value) {
            $studentId = (int) $studentId;

            if (! in_array($studentId, $allowed, true)) {
                continue;
            }

            $value = is_string($value) ? trim($value) : $value;

            if ($value === '' || $value === null) {
                $clean[$studentId] = null;
            } elseif (is_string($value) && strtoupper($value) === 'A') {
                $clean[$studentId] = 'A';
            } elseif (is_numeric($value) && (float) $value >= 0 && (float) $value <= $max) {
                $clean[$studentId] = round((float) $value, 2);
            } else {
                throw ValidationException::withMessages(['marks.'.$studentId => 'Marks are from 0 to '.rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.').', or A for absent.']);
            }
        }

        DB::transaction(function () use ($paper, $clean, $by) {
            foreach ($clean as $studentId => $value) {
                if ($value === null) {
                    ExamMark::withoutGlobalScopes()->where('exam_paper_id', $paper->id)->where('student_id', $studentId)->delete();

                    continue;
                }

                $mark = ExamMark::withoutGlobalScopes()->firstOrNew(['exam_paper_id' => $paper->id, 'student_id' => $studentId]);
                $mark->shop_id = $paper->shop_id;
                $mark->fill(['marks' => $value === 'A' ? null : $value, 'absent' => $value === 'A', 'user_id' => $by->id])->save();
            }
        });

        return count(array_filter($clean, fn ($v) => $v !== null));
    }

    /**
     * Publishes the results. On a plan with Automatic exam results (and the
     * school's WhatsApp and school alerts on), school:alerts sends them.
     */
    public static function publish(Exam $exam, ?int $userId): void
    {
        if ($exam->isPublished()) {
            return;
        }

        if (! ExamPaper::withoutGlobalScopes()->where('exam_id', $exam->id)->exists()) {
            throw ValidationException::withMessages(['exam' => 'Add the exam\'s papers and marks first.']);
        }

        $exam->forceFill(['status' => ExamStatus::Published, 'published_at' => now(), 'published_by' => $userId])->save();
    }

    /** Back to entering marks (to fix one): parents stop seeing it until it is published again. */
    public static function reopen(Exam $exam): void
    {
        $exam->forceFill(['status' => ExamStatus::Draft, 'published_at' => null, 'published_by' => null])->save();
    }

    /** Whether results go out by themselves on publish for this shop (the plan feature). */
    public static function sendsAutomatically(Shop $shop): bool
    {
        return (bool) $shop->{FeatureKey::ResultAlerts->column()};
    }

    /** Whether results can be sent on WhatsApp at all from this shop: its own WhatsApp, with school alerts on. */
    public static function canSend(Shop $shop): bool
    {
        return (bool) $shop->whatsapp_messaging_enabled && (bool) $shop->school_alerts_enabled && $shop->usesTool(EducationTool::Exams);
    }

    /**
     * The students of a published exam whose result isn't sent yet (those
     * with every paper marked).
     *
     * @return \Illuminate\Support\Collection<int, Student>
     */
    public static function unsent(Exam $exam, int $limit = 1000): \Illuminate\Support\Collection
    {
        if (! $exam->isPublished()) {
            return collect();
        }

        $sent = ExamResultNotice::withoutGlobalScopes()->where('exam_id', $exam->id)->pluck('student_id')->map(fn ($id) => (int) $id)->all();
        $results = new ExamResults($exam);

        return $results->students()
            ->reject(fn (Student $s) => in_array($s->id, $sent, true) || $s->status !== StudentStatus::Active)
            ->filter(fn (Student $s) => $results->forStudent($s)['complete'])
            ->take($limit)
            ->values();
    }

    /**
     * Sends each family their child's result once (the Send results button,
     * and school:alerts on plans that send automatically).
     *
     * @return array{sent: int, failed: int}
     */
    public static function sendResults(Exam $exam, CustomerNotifications $notifications, int $limit = 1000): array
    {
        $shop = Shop::findOrFail($exam->shop_id);

        if (! self::canSend($shop)) {
            throw ValidationException::withMessages(['send' => 'Turn on Customer Messages and school alerts to send results on WhatsApp. You can still send each one from its WhatsApp link.']);
        }

        $sent = 0;
        $failed = 0;

        foreach (self::unsent($exam, $limit) as $student) {
            // Marked before sending, so a failure is logged in Customer Messages and never retried in a loop.
            $notice = ExamResultNotice::withoutGlobalScopes()->firstOrCreate(['exam_id' => $exam->id, 'student_id' => $student->id], ['shop_id' => $exam->shop_id, 'notified_at' => now()]);

            try {
                $notification = $notifications->examResult($notice);
                $notification->status === \App\Enums\NotificationStatus::Sent ? $sent++ : $failed++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /** The result as text for a parent, to send by hand (a wa.me link): the template's own words. */
    public static function resultText(Exam $exam, Student $student, string $link): string
    {
        $r = (new ExamResults($exam))->forStudent($student);

        return $student->name."'s ".$exam->name.' result: '.self::number($r['obtained']).'/'.self::number($r['total']).' ('.self::number($r['percent']).'%), position '.self::positionLabel($r).'. Report card: '.$link;
    }

    /** "3rd", or "not ranked" for a fail or an incomplete result. */
    public static function positionLabel(array $result): string
    {
        $p = $result['position'] ?? null;

        if ($p === null) {
            return 'not ranked';
        }

        $suffix = in_array($p % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$p % 10] ?? 'th');

        return $p.$suffix;
    }

    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    protected static function assertDraft(Exam $exam): void
    {
        if ($exam->isPublished()) {
            throw ValidationException::withMessages(['exam' => 'This exam is published. Reopen it to change papers or marks.']);
        }
    }
}
