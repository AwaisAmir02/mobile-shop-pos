<?php

namespace App\ReportQueries;

use App\Actions\GradingScales;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\GradingScale;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * An exam's results (Education group P2): the one calculation the results
 * screen, report cards, the parent's link and the result message all ask.
 *
 * - A paper is passed with at least its pass mark; absent is 0 and fails it;
 *   a paper with no marks entered leaves the result incomplete.
 * - The result is over the student's class papers (or, for an academy
 *   student with none, their batch tests): total, percentage, grade on the
 *   class's grading scale (else the school's default). Failing any one paper
 *   fails the result, and a fail takes the scale's lowest grade.
 * - Position is within the section (not the whole class), by percentage,
 *   ties sharing a place and the next place skipped ("1, 1, 3"). A fail or an
 *   incomplete result isn't ranked. A batch test is ranked within its batch,
 *   on the paper's own row.
 */
class ExamResults
{
    /** @var Collection<int, ExamPaper>|null */
    protected ?Collection $papers = null;

    /** @var array<string, ExamMark>|null "paperId:studentId" */
    protected ?array $marks = null;

    /** @var array<int, array<int, int>> batch id => student ids in it */
    protected array $batchMembers = [];

    /** @var array<int, array> student id => result */
    protected array $results = [];

    /** @var array<int, array<int, ?int>> group key => student id => position */
    protected array $positions = [];

    public function __construct(protected Exam $exam) {}

    /** @return Collection<int, ExamPaper> */
    public function papers(): Collection
    {
        return $this->papers ??= ExamPaper::withoutGlobalScopes()
            ->with(['subject' => fn ($q) => $q->withoutGlobalScopes(), 'schoolClass' => fn ($q) => $q->withoutGlobalScopes(), 'batch' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('exam_id', $this->exam->id)->orderBy('school_class_id')->orderBy('batch_id')->orderBy('id')->get();
    }

    /**
     * Everyone who sits a paper of this exam: the active students of each
     * paper's class or batch, and anyone already marked on it.
     *
     * @return Collection<int, Student>
     */
    public function students(): Collection
    {
        $papers = $this->papers();
        $classIds = $papers->pluck('school_class_id')->filter()->unique()->all();
        $marked = ExamMark::withoutGlobalScopes()->whereIn('exam_paper_id', $papers->pluck('id'))->distinct()->pluck('student_id')->all();
        $inBatches = collect($papers->pluck('batch_id')->filter()->unique())->flatMap(fn ($id) => $this->membersOf((int) $id))->all();

        return Student::withoutGlobalScopes()->with(['section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])])
            ->where('shop_id', $this->exam->shop_id)
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->where('status', StudentStatus::Active->value)->whereIn('class_section_id', ClassSection::withoutGlobalScopes()->whereIn('school_class_id', $classIds)->select('id')))
                ->orWhereIn('id', $marked)
                ->orWhereIn('id', $inBatches))
            ->orderBy('name')->orderBy('id')
            ->get();
    }

    /**
     * One student's result.
     *
     * @return array{student: Student, papers: list<array>, obtained: float, total: float, percent: float, complete: bool, passed: bool, grade: string, remark: string, position: ?int, group: string}
     */
    public function forStudent(Student $student): array
    {
        return $this->compute($student) + ['position' => $this->positionOf($student)];
    }

    /** The result without its position (positions need every result of the group first). */
    protected function compute(Student $student): array
    {
        if (isset($this->results[$student->id])) {
            return $this->results[$student->id];
        }

        $student->loadMissing(['section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()])]);
        $classId = $student->section?->school_class_id;
        $scale = GradingScales::for($this->exam->shop_id, $student->section?->schoolClass);
        $lowest = $this->lowestGrade($scale);
        $marks = $this->marks();
        $rows = [];

        foreach ($this->papers() as $paper) {
            $sits = $paper->batch_id !== null
                ? in_array($student->id, $this->membersOf((int) $paper->batch_id), true) || isset($marks[$paper->id.':'.$student->id])
                : $classId !== null && $paper->school_class_id === $classId;

            if (! $sits) {
                continue;
            }

            $mark = $marks[$paper->id.':'.$student->id] ?? null;
            $entered = $mark !== null;
            $absent = (bool) $mark?->absent;
            $obtained = $entered && ! $absent ? (float) $mark->marks : 0.0;
            $max = (float) $paper->max_marks;
            $passed = $entered && ! $absent && round($obtained, 2) >= round((float) $paper->pass_marks, 2);
            $percent = $max > 0 ? round($obtained / $max * 100, 2) : 0.0;

            $rows[] = [
                'paper' => $paper,
                'subject' => $paper->subject?->name ?? 'Paper',
                'batch' => $paper->batch_id !== null,
                'max' => $max,
                'pass' => (float) $paper->pass_marks,
                'obtained' => $obtained,
                'entered' => $entered,
                'absent' => $absent,
                'passed' => $passed,
                'grade' => ! $entered ? '' : ($passed ? $scale->gradeFor($percent)['grade'] : $lowest),
                'position' => $paper->batch_id !== null && $passed ? $this->batchPosition($paper, $student) : null,
            ];
        }

        // The result is over the class papers; an academy student without any is judged on their batch tests.
        $main = collect($rows)->where('batch', false);
        $main = $main->isEmpty() ? collect($rows) : $main;
        $obtained = round($main->sum('obtained'), 2);
        $total = round($main->sum('max'), 2);
        $percent = $total > 0 ? round($obtained / $total * 100, 2) : 0.0;
        $complete = $main->isNotEmpty() && $main->every(fn ($r) => $r['entered']);
        $passed = $complete && $main->every(fn ($r) => $r['passed']);
        $grade = $passed ? $scale->gradeFor($percent) : ['grade' => $complete ? $lowest : '', 'remark' => $complete ? 'Fail' : 'Marks not complete'];

        $this->results[$student->id] = [
            'student' => $student,
            'papers' => $rows,
            'obtained' => $obtained,
            'total' => $total,
            'percent' => $percent,
            'complete' => $complete,
            'passed' => $passed,
            'grade' => $grade['grade'],
            'remark' => $grade['remark'],
            'group' => $student->section !== null && $main->contains(fn ($r) => ! $r['batch']) ? $student->section->label() : ($main->first()['paper']?->batch?->name ?? ''),
            'group_key' => $student->section !== null && $main->contains(fn ($r) => ! $r['batch']) ? 's'.$student->class_section_id : ($main->count() === 1 ? 'b'.$main->first()['paper']->id : null),
        ];

        return $this->results[$student->id];
    }

    /**
     * A section's results, best first (unranked at the end, by name).
     *
     * @return Collection<int, array>
     */
    public function forSection(ClassSection $section): Collection
    {
        return $this->students()->where('class_section_id', $section->id)
            ->map(fn (Student $s) => $this->forStudent($s))
            ->filter(fn (array $r) => $r['papers'] !== [])
            ->sortBy(fn (array $r) => [$r['position'] ?? PHP_INT_MAX, $r['student']->name])
            ->values();
    }

    /** @return Collection<int, array> a batch's results on its test, best first */
    public function forBatchPaper(ExamPaper $paper): Collection
    {
        $ids = $this->membersOf((int) $paper->batch_id);
        $marked = collect($this->marks())->filter(fn (ExamMark $m) => $m->exam_paper_id === $paper->id)->pluck('student_id')->all();

        return Student::withoutGlobalScopes()->whereIn('id', array_unique(array_merge($ids, $marked)))->orderBy('name')->get()
            ->map(fn (Student $s) => $this->forStudent($s))
            ->sortBy(fn (array $r) => [collect($r['papers'])->firstWhere('paper.id', $paper->id)['position'] ?? PHP_INT_MAX, $r['student']->name])
            ->values();
    }

    /** "1, 1, 3": the position of each ranked student in a group. */
    protected function positionOf(Student $student): ?int
    {
        $result = $this->results[$student->id] ?? null;
        $key = $result['group_key'] ?? null;

        if ($result === null || $key === null || ! $result['passed']) {
            return null;
        }

        if (! isset($this->positions[$key])) {
            $members = str_starts_with($key, 's')
                ? $this->students()->where('class_section_id', (int) substr($key, 1))
                : Student::withoutGlobalScopes()->whereIn('id', $this->membersOf((int) $this->papers()->firstWhere('id', (int) substr($key, 1))?->batch_id))->get();

            $scores = [];

            foreach ($members as $member) {
                $r = $this->compute($member);

                if (($r['group_key'] ?? null) === $key && $r['passed']) {
                    $scores[$member->id] = $r['percent'];
                }
            }

            $this->positions[$key] = self::rank($scores);
        }

        return $this->positions[$key][$student->id] ?? null;
    }

    protected function batchPosition(ExamPaper $paper, Student $student): ?int
    {
        $key = 'p'.$paper->id;

        if (! isset($this->positions[$key])) {
            $scores = [];

            foreach ($this->marks() as $mark) {
                if ($mark->exam_paper_id === $paper->id && ! $mark->absent && round((float) $mark->marks, 2) >= round((float) $paper->pass_marks, 2)) {
                    $scores[$mark->student_id] = round((float) $mark->marks, 2);
                }
            }

            $this->positions[$key] = self::rank($scores);
        }

        return $this->positions[$key][$student->id] ?? null;
    }

    /**
     * Competition ranking: equal scores share a place and the next place is skipped.
     *
     * @param  array<int, float>  $scores  id => score
     * @return array<int, int> id => position
     */
    public static function rank(array $scores): array
    {
        arsort($scores);
        $positions = [];
        $place = 0;
        $previous = null;
        $seen = 0;

        foreach ($scores as $id => $score) {
            $seen++;

            if ($previous === null || round($score, 2) < round($previous, 2)) {
                $place = $seen;
                $previous = $score;
            }

            $positions[$id] = $place;
        }

        return $positions;
    }

    /** @return array<string, ExamMark> */
    protected function marks(): array
    {
        return $this->marks ??= ExamMark::withoutGlobalScopes()->whereIn('exam_paper_id', $this->papers()->pluck('id'))->get()
            ->keyBy(fn (ExamMark $m) => $m->exam_paper_id.':'.$m->student_id)->all();
    }

    /** @return list<int> */
    protected function membersOf(int $batchId): array
    {
        return $this->batchMembers[$batchId] ??= DB::table('batch_students')->where('batch_id', $batchId)->whereNull('left_on')->pluck('student_id')->map(fn ($id) => (int) $id)->all();
    }

    protected function lowestGrade(GradingScale $scale): string
    {
        $bands = $scale->sortedBands();

        return $bands === [] ? 'F' : $bands[count($bands) - 1]['grade'];
    }
}
