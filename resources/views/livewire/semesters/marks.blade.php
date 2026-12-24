<?php

use App\Actions\CourseRegistrations;
use App\Actions\Exams;
use App\Enums\CourseStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Models\Subject;
use App\Support\ClassScope;
use App\Support\GradePoints;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * Marks for one course of a semester, out of 100, for everyone registered on
 * it (withdrawn students aside). The grade shown follows from the college's
 * grade point table and is fixed when the semester is published. A teacher
 * limited to their own classes enters marks only where they teach the course
 * (their section subjects under Classes).
 */
new class extends Component
{
    use Toasts;

    public Semester $semester;

    public string $subjectId = '';

    /** @var array<int, string> registration id => marks */
    public array $marks = [];

    public function mount(Semester $semester): void
    {
        $this->semester = $semester;
        $this->subjectId = (string) ($this->courses()->first()?->id ?? '');
        $this->loadMarks();
    }

    public function updatedSubjectId(): void
    {
        $this->resetErrorBag();
        $this->loadMarks();
    }

    /** @return Collection<int, Subject> courses someone is registered on this semester */
    protected function courses(): Collection
    {
        $ids = CourseRegistration::query()->where('semester_id', $this->semester->id)->distinct()->pluck('subject_id');

        return Subject::query()->whereIn('id', $ids)->orderBy('code')->orderBy('name')->get();
    }

    /** @return Collection<int, CourseRegistration> the rows this user may mark */
    protected function rows(): Collection
    {
        if ($this->subjectId === '') {
            return collect();
        }

        $rows = CourseRegistration::query()->with('student.section.schoolClass')
            ->where('semester_id', $this->semester->id)->where('subject_id', (int) $this->subjectId)
            ->where('status', CourseStatus::Registered->value)->get()
            ->sortBy(fn (CourseRegistration $r) => [$r->student?->section?->label(), $r->student?->name])->values();

        return $rows->filter(fn (CourseRegistration $r) => $r->student !== null
            && ClassScope::allowsSubject(Auth::user(), (int) $r->student->class_section_id, (int) $this->subjectId))->values();
    }

    protected function loadMarks(): void
    {
        $this->marks = $this->rows()->mapWithKeys(fn (CourseRegistration $r) => [$r->id => $r->marks === null ? '' : Exams::number((float) $r->marks)])->all();
    }

    public function save(): void
    {
        $allowed = $this->rows()->pluck('id')->all();
        $marks = collect($this->marks)->only($allowed)->all();

        try {
            $saved = CourseRegistrations::saveMarks($this->semester, Subject::findOrFail((int) $this->subjectId), $marks, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->resetErrorBag();
        $this->loadMarks();
        $this->toastSuccess($saved.' mark(s) saved.');
    }

    public function with(): array
    {
        return [
            'courses' => $this->courses(),
            'rows' => $this->rows(),
            'bands' => GradePoints::bandsFor(Auth::user()->shop),
            'open' => ! $this->semester->isPublished(),
        ];
    }
}; ?>

<div data-semester-marks>
    @if ($courses->isEmpty())
        <x-ui.empty-state title="No courses registered yet" description="Register students for their courses first (the Courses tab)." />
    @else
        <div wire:key="marks-course-{{ $semester->id }}-{{ $subjectId }}" class="mb-3 w-full sm:w-80">
            <x-ui.field label="Course" for="marks-course">
                <x-ui.select wire:model.live="subjectId" id="marks-course">
                    @foreach ($courses as $course)
                        <option value="{{ $course->id }}">{{ $course->courseLabel() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </div>

        @if ($rows->isEmpty())
            <x-ui.empty-state title="No one to mark" description="Nobody you teach is registered on this course." />
        @else
            <form wire:submit="save">
                <x-ui.table :headers="['Student', 'Marks / 100', 'Grade']" data-marks-list>
                    @foreach ($rows as $row)
                        @php($value = $marks[$row->id] ?? '')
                        @php($grade = is_numeric($value) ? GradePoints::gradeFor((float) $value, $bands) : null)
                        <tr wire:key="mark-{{ $row->id }}">
                            <td class="px-4 py-2 text-sm">
                                <span class="font-semibold text-ink">{{ $row->student->name }}{{ $row->is_repeat ? ' (R)' : '' }}</span>
                                <span class="block text-xs text-ink-faint">{{ $row->student->section?->label() }}</span>
                            </td>
                            <td class="px-4 py-2 text-sm">
                                @if ($open)
                                    <x-ui.input wire:model.blur="marks.{{ $row->id }}" type="number" min="0" max="100" step="0.01" class="w-24" aria-label="Marks of {{ $row->student->name }}" />
                                    <x-ui.error :messages="$errors->get('marks.'.$row->id)" />
                                @else
                                    <span class="tabular-nums">{{ $value === '' ? '—' : $value }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-sm tabular-nums">
                                @if (! $open)
                                    {{ $row->gradeLabel() }}{{ $row->grade_points !== null ? ' · '.number_format((float) $row->grade_points, 2) : '' }}
                                @elseif ($grade)
                                    {{ $grade['grade'] }} · {{ number_format($grade['points'], 2) }}
                                @else
                                    <span class="text-ink-faint">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
                @if ($open)
                    <div class="mt-3 flex justify-end"><x-ui.button type="submit" data-save-marks>Save marks</x-ui.button></div>
                @else
                    <p class="mt-2 text-xs text-ink-faint">Published: reopen the semester to change marks.</p>
                @endif
            </form>
        @endif
    @endif
</div>
