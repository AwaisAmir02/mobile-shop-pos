<?php

use App\Actions\CourseRegistrations;
use App\Actions\Exams;
use App\Actions\SemesterFees;
use App\Enums\AcademicMode;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Support\ClassScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * A semester's course registration, one section (intake) at a time: register
 * the whole section for its core courses, then change any student's list for
 * electives and repeats, or withdraw a course (W). Only someone who sees
 * every class changes registrations; a teacher limited to their own classes
 * sees their sections' lists.
 */
new class extends Component
{
    use Toasts;

    public Semester $semester;

    public string $sectionId = '';

    /** @var list<string> */
    public array $bulkCourses = [];

    public ?int $studentId = null;

    /** @var list<string> */
    public array $courseIds = [];

    public function mount(Semester $semester): void
    {
        $this->semester = $semester;
        $this->sectionId = (string) ($this->sections()->first()?->id ?? '');
    }

    /** @return Collection<int, ClassSection> */
    protected function sections(): Collection
    {
        $visible = ClassScope::sectionIdsFor(Auth::user());

        return ClassSection::query()->with('schoolClass')
            ->whereHas('schoolClass', fn ($q) => $q->where('academic_mode', AcademicMode::Semester->value))
            ->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))
            ->get()->sortBy(fn (ClassSection $s) => $s->label())->values();
    }

    protected function section(): ?ClassSection
    {
        return $this->sectionId === '' ? null : $this->sections()->firstWhere('id', (int) $this->sectionId);
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openBulk(): void
    {
        $this->guardManage();
        $section = $this->section();
        $credited = Subject::query()->where('credit_hours', '>', 0)->pluck('id')->all();
        $this->bulkCourses = $section?->subjects()->pluck('subject_id')->filter(fn ($id) => in_array($id, $credited, true))
            ->map(fn ($id) => (string) $id)->values()->all() ?? [];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bulk-courses');
    }

    public function registerSection(): void
    {
        $this->guardManage();
        $section = $this->section();
        abort_if($section === null, 404);

        try {
            $added = CourseRegistrations::registerSection($this->semester, $section, array_map('intval', $this->bulkCourses), Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag(['bulkCourses' => collect($e->errors())->flatten()->all()]);

            return;
        }

        $this->dispatch('close-modal', name: 'bulk-courses');
        $this->toastSuccess($added > 0 ? $added.' course registration(s) added.' : 'Everyone already had those courses.');
    }

    public function openStudent(int $id): void
    {
        $this->guardManage();
        $student = Student::findOrFail($id);
        $this->studentId = $student->id;
        $this->courseIds = CourseRegistration::query()->where('semester_id', $this->semester->id)->where('student_id', $student->id)
            ->pluck('subject_id')->map(fn ($id) => (string) $id)->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'student-courses');
    }

    public function saveStudent(): void
    {
        $this->guardManage();

        try {
            CourseRegistrations::setCourses($this->semester, Student::findOrFail($this->studentId), array_map('intval', $this->courseIds), Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag(['courseIds' => collect($e->errors())->flatten()->all()]);

            return;
        }

        $this->dispatch('close-modal', name: 'student-courses');
        $this->toastSuccess('Courses saved.');
    }

    public function setWithdrawn(int $registrationId, bool $withdrawn): void
    {
        $this->guardManage();
        $row = CourseRegistration::query()->where('semester_id', $this->semester->id)->findOrFail($registrationId);

        try {
            CourseRegistrations::setWithdrawn($row, $withdrawn);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($withdrawn ? 'Withdrawn: it shows as W and is left out of GPA.' : 'Back on the course.');
    }

    public function with(): array
    {
        $section = $this->section();
        $students = $section?->students()->get() ?? collect();
        $registrations = CourseRegistration::query()->with('subject')->where('semester_id', $this->semester->id)
            ->whereIn('student_id', $students->pluck('id'))->orderBy('id')->get()->groupBy('student_id');
        $student = $this->studentId ? $students->firstWhere('id', $this->studentId) : null;

        // Earlier attempts of each course, for the student being edited: a repeat is marked by itself.
        $earlier = $student === null ? collect() : CourseRegistration::query()->with('semester')
            ->where('student_id', $student->id)->where('semester_id', '!=', $this->semester->id)
            ->whereHas('semester', fn ($q) => $q->where('starts_on', '<', $this->semester->starts_on->toDateString()))
            ->get()->groupBy('subject_id');

        return [
            'sections' => $this->sections(),
            'section' => $section,
            'students' => $students,
            'registrations' => $registrations,
            'courses' => Subject::query()->where('credit_hours', '>', 0)->orderBy('code')->orderBy('name')->get(),
            'editing' => $student,
            'editingRows' => $student ? ($registrations->get($student->id) ?? collect()) : collect(),
            'earlier' => $earlier,
            'limited' => ClassScope::limited(Auth::user()),
            'open' => ! $this->semester->isPublished(),
        ];
    }
}; ?>

<div data-semester-courses>
    @if ($sections->isEmpty())
        <x-ui.empty-state title="No class runs in semesters yet"
            description="Under Classes, set a programme to run in semesters. Its sections are your intakes; students register for courses here." />
    @else
        <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
            <div wire:key="courses-section-{{ $semester->id }}-{{ $sectionId }}" class="w-full sm:w-72">
                <x-ui.field label="Section" for="courses-section">
                    <x-ui.select wire:model.live="sectionId" id="courses-section">
                        @foreach ($sections as $option)
                            <option value="{{ $option->id }}">{{ $option->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            @if (! $limited && $open && $section)
                <x-ui.button variant="secondary" wire:click="openBulk" data-bulk-register>Register the section</x-ui.button>
            @endif
        </div>

        @if ($courses->isEmpty())
            <x-ui.alert variant="warning" class="mb-3">No course has credit hours yet. Give subjects a code and credit hours under Classes → Subjects.</x-ui.alert>
        @endif

        @if ($students->isEmpty())
            <x-ui.empty-state title="Nobody studying in this section" description="Admit students to it under Students." />
        @else
            <x-ui.table :headers="['Student', 'Courses', 'Credit hrs', '']" data-course-list>
                @foreach ($students as $student)
                    @php($rows = $registrations->get($student->id) ?? collect())
                    <tr wire:key="reg-{{ $student->id }}">
                        <td class="px-4 py-2.5 text-sm">
                            <a href="{{ route('students.show', $student) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $student->name }}</a>
                            <span class="block text-xs text-ink-faint">{{ $student->admission_no }}</span>
                        </td>
                        <td class="px-4 py-2.5 text-xs text-ink-muted">
                            @forelse ($rows as $row)
                                <span class="mr-1 inline-block {{ $row->isWithdrawn() ? 'line-through' : '' }}">
                                    {{ $row->subject?->code ?: $row->subject?->name }}{{ $row->is_repeat ? ' (R)' : '' }}
                                </span>
                            @empty
                                <span class="text-ink-faint">None yet</span>
                            @endforelse
                        </td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ Exams::number((float) $rows->reject->isWithdrawn()->sum('credit_hours')) }}</td>
                        <td class="px-4 py-2.5 text-right text-sm">
                            @if (! $limited && $open)
                                <x-ui.button size="sm" variant="ghost" wire:click="openStudent({{ $student->id }})" data-edit-courses="{{ $student->id }}">Courses</x-ui.button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="mt-2 text-xs text-ink-faint">(R) repeats an earlier attempt; a struck-out course is withdrawn (W).</p>
        @endif
    @endif

    <x-ui.modal name="bulk-courses" max-width="lg">
        <form wire:submit="registerSection" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Register {{ $section?->label() }}</h2>
            <p class="text-sm text-ink-muted">Every student studying in the section gets these courses; what each already has stays. Electives and repeats are set per student.</p>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach ($courses as $course)
                    <x-ui.checkbox wire:model="bulkCourses" value="{{ $course->id }}" :label="$course->courseLabel().' · '.SemesterFees::hoursLabel($course->creditHours())" />
                @endforeach
            </div>
            <x-ui.error :messages="$errors->get('bulkCourses')" />
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bulk-courses' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Register</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="student-courses" max-width="lg">
        <form wire:submit="saveStudent" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Courses of {{ $editing?->name }}</h2>
            <div class="space-y-2">
                @foreach ($courses as $course)
                    @php($before = $earlier->get($course->id))
                    @php($mine = $editingRows->firstWhere('subject_id', $course->id))
                    <div wire:key="sc-{{ $studentId }}-{{ $course->id }}">
                        <x-ui.checkbox wire:model="courseIds" value="{{ $course->id }}" :label="$course->courseLabel().' · '.SemesterFees::hoursLabel($course->creditHours())" />
                        @if ($before || $mine)
                            <p class="mt-0.5 pl-7 text-xs text-ink-faint">
                                @if ($before)
                                    Taken {{ $before->map(fn ($r) => $r->semester?->name.' ('.$r->gradeLabel().')')->implode(', ') }}
                                @endif
                                @if ($mine)
                                    {{ $before ? '·' : '' }}
                                    <button type="button" wire:click="setWithdrawn({{ $mine->id }}, {{ $mine->isWithdrawn() ? 'false' : 'true' }})"
                                        class="font-semibold text-link hover:underline">{{ $mine->isWithdrawn() ? 'Undo withdraw' : 'Withdraw' }}</button>
                                @endif
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>
            <x-ui.error :messages="$errors->get('courseIds')" />
            <p class="text-xs text-ink-faint">
                Unticking removes a course. One with marks entered can only be withdrawn.
                Fees follow: an unpaid semester voucher is reissued; on a paid one, added credit hours go on the next voucher.
            </p>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'student-courses' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
