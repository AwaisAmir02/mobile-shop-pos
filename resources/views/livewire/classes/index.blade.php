<?php

use App\Actions\GradingScales;
use App\Actions\SchoolClasses;
use App\Actions\Subjects;
use App\Enums\AcademicMode;
use App\Enums\EducationTool;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\Employee;
use App\Models\GradingScale;
use App\Models\SchoolClass;
use App\Models\SectionSubject;
use App\Models\Subject;
use App\Support\BranchContext;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Classes (Education group): the classes, their sections, how many study in
 * each, and who teaches each section. A teacher whose role is limited to
 * their own classes sees only theirs, and can't change any of it.
 *
 * P2: the school's subjects (with each one's pass mark), which subjects each
 * section studies and who teaches each there (App\Actions\Subjects: the
 * timetable, marks entry and the tuition fee share all read it), and the
 * grading scale a class uses when it isn't the school's default.
 *
 * A college with semesters also sets which classes run in semesters (a BS
 * programme) and each subject's course code and credit hours.
 */
new #[Layout('layouts.app')] #[Title('Classes')] class extends Component
{
    use Toasts;

    public ?int $classId = null;
    public string $className = '';
    public string $sectionNames = '';

    public ?int $sectionClassId = null;
    public string $sectionName = '';

    public ?int $teachersSectionId = null;
    /** @var list<int> */
    public array $teacherIds = [];

    public ?int $subjectsSectionId = null;
    /** @var array<int, array{on: bool, employee_id: string, share_percent: string}> subject id => row */
    public array $sectionSubjects = [];

    public ?int $subjectId = null;
    public string $subjectName = '';
    public string $subjectPass = '';
    public string $subjectCode = '';
    public string $subjectCredits = '';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function openCreate(): void
    {
        $this->guardManage();
        $this->reset(['classId', 'className', 'sectionNames']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'class-form');
    }

    public function openRename(int $id): void
    {
        $this->guardManage();
        $class = SchoolClass::findOrFail($id);
        $this->classId = $class->id;
        $this->className = $class->name;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'class-form');
    }

    public function saveClass(): void
    {
        $this->guardManage();

        try {
            if ($this->classId) {
                SchoolClasses::rename(SchoolClass::findOrFail($this->classId), $this->className);
            } else {
                SchoolClasses::create(Auth::user()->shop_id, $this->className, preg_split('/[,\s]+/', $this->sectionNames, -1, PREG_SPLIT_NO_EMPTY));
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'class-form');
        $this->toastSuccess('Saved.');
    }

    public function removeClass(int $id): void
    {
        $this->guardManage();

        try {
            SchoolClasses::remove(SchoolClass::findOrFail($id));
            $this->toastSuccess('Class removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openSection(int $classId): void
    {
        $this->guardManage();
        $this->sectionClassId = SchoolClass::findOrFail($classId)->id;
        $this->sectionName = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'section-form');
    }

    public function addSection(): void
    {
        $this->guardManage();

        try {
            SchoolClasses::addSection(SchoolClass::findOrFail($this->sectionClassId), $this->sectionName);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'section-form');
        $this->toastSuccess('Section added.');
    }

    public function removeSection(int $id): void
    {
        $this->guardManage();

        try {
            SchoolClasses::removeSection(ClassSection::findOrFail($id));
            $this->toastSuccess('Section removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openTeachers(int $sectionId): void
    {
        $this->guardManage();
        $section = ClassSection::findOrFail($sectionId);
        $this->teachersSectionId = $section->id;
        $this->teacherIds = $section->teachers()->pluck('employees.id')->all();
        $this->dispatch('open-modal', name: 'teachers-form');
    }

    public function saveTeachers(): void
    {
        $this->guardManage();
        SchoolClasses::setTeachers(ClassSection::findOrFail($this->teachersSectionId), $this->teacherIds);
        $this->dispatch('close-modal', name: 'teachers-form');
        $this->toastSuccess('Teachers saved.');
    }

    public function openSubjects(int $sectionId): void
    {
        $this->guardManage();
        $section = ClassSection::findOrFail($sectionId);
        $this->subjectsSectionId = $section->id;
        $taught = SectionSubject::query()->where('class_section_id', $section->id)->get()->keyBy('subject_id');
        $this->sectionSubjects = Subject::query()->orderBy('sort_order')->orderBy('name')->get()->mapWithKeys(fn (Subject $s) => [$s->id => [
            'on' => $taught->has($s->id),
            'employee_id' => (string) ($taught->get($s->id)?->employee_id ?? ''),
            'share_percent' => $taught->has($s->id) && (float) $taught[$s->id]->share_percent > 0 ? rtrim(rtrim((string) $taught[$s->id]->share_percent, '0'), '.') : '',
        ]])->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'subjects-form');
    }

    public function saveSubjects(): void
    {
        $this->guardManage();
        $rows = collect($this->sectionSubjects)->filter(fn ($row) => (bool) ($row['on'] ?? false))->all();

        try {
            Subjects::setForSection(ClassSection::findOrFail($this->subjectsSectionId), $rows);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'subjects-form');
        $this->toastSuccess('Subjects saved.');
    }

    public function openSubject(?int $id = null): void
    {
        $this->guardManage();
        $subject = $id ? Subject::findOrFail($id) : null;
        $this->subjectId = $subject?->id;
        $this->subjectName = $subject?->name ?? '';
        $this->subjectPass = $subject ? rtrim(rtrim((string) $subject->pass_percent, '0'), '.') : (string) Subject::DEFAULT_PASS_PERCENT;
        $this->subjectCode = (string) ($subject?->code ?? '');
        $this->subjectCredits = $subject?->credit_hours !== null ? rtrim(rtrim((string) $subject->credit_hours, '0'), '.') : '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'subject-form');
    }

    public function saveSubject(): void
    {
        $this->guardManage();

        try {
            $fields = ['name' => $this->subjectName, 'pass_percent' => $this->subjectPass]
                + ($this->semestersOn() ? ['code' => $this->subjectCode, 'credit_hours' => $this->subjectCredits] : []);
            Subjects::save(Auth::user()->shop_id, $fields, $this->subjectId ? Subject::findOrFail($this->subjectId) : null);
        } catch (ValidationException $e) {
            $keys = ['name' => 'subjectName', 'pass_percent' => 'subjectPass', 'code' => 'subjectCode', 'credit_hours' => 'subjectCredits'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$keys[$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'subject-form');
        $this->toastSuccess('Subject saved.');
    }

    public function removeSubject(int $id): void
    {
        $this->guardManage();

        try {
            Subjects::remove(Subject::findOrFail($id));
            $this->toastSuccess('Subject removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function setScale(int $classId, string $scaleId): void
    {
        $this->guardManage();

        try {
            GradingScales::setForClass(SchoolClass::findOrFail($classId), $scaleId !== '' ? (int) $scaleId : null);
            $this->toastSuccess('Grading scale saved.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function setMode(int $classId, string $mode): void
    {
        $this->guardManage();

        try {
            SchoolClasses::setMode(SchoolClass::findOrFail($classId), AcademicMode::from($mode));
            $this->toastSuccess($mode === AcademicMode::Semester->value
                ? 'Runs in semesters now: register its students\' courses under Semesters. Monthly fees stop for it.'
                : 'Back to annual.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    protected function semestersOn(): bool
    {
        return Auth::user()->shop->usesTool(EducationTool::Semesters);
    }

    /** Only someone who sees every class can change them. */
    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function with(): array
    {
        $visible = ClassScope::sectionIdsFor(Auth::user());

        $classes = SchoolClass::query()
            ->with(['sections' => fn ($q) => $q->when($visible !== null, fn ($q) => $q->whereIn('id', $visible))->with(['teachers', 'subjects.subject', 'subjects.teacher'])->withCount(['students as studying_count'])])
            ->orderBy('sort_order')->orderBy('name')
            ->get()
            ->when($visible !== null, fn ($c) => $c->filter(fn (SchoolClass $class) => $class->sections->isNotEmpty())->values());

        return [
            'classes' => $classes,
            'limited' => $visible !== null,
            'employees' => Employee::query()->where('is_active', true)->orderBy('name')->get(),
            'teachersSection' => $this->teachersSectionId ? ClassSection::with('schoolClass')->find($this->teachersSectionId) : null,
            'subjectsSection' => $this->subjectsSectionId ? ClassSection::with('schoolClass')->find($this->subjectsSectionId) : null,
            'subjects' => Subject::query()->orderBy('sort_order')->orderBy('name')->get(),
            'scales' => GradingScale::query()->orderByDesc('is_default')->orderBy('name')->get(),
            'examsOn' => Auth::user()->shop->usesTool(EducationTool::Exams),
            'semestersOn' => $this->semestersOn(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('students.index') }}" back-label="Students" subtitle="Classes, sections and who teaches them">
            Classes
        </x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button variant="secondary" wire:click="openSubject" data-add-subject>Add Subject</x-ui.button>
            <x-ui.button wire:click="openCreate" data-add-class>Add Class</x-ui.button>
        </div>

        @if ($subjects->isNotEmpty())
            <x-ui.card class="mb-4">
                <h2 class="text-sm font-bold text-ink">Subjects</h2>
                <div class="mt-2 flex flex-wrap gap-2" data-subjects>
                    @foreach ($subjects as $subject)
                        <span class="inline-flex items-center gap-1 rounded-full border border-line px-3 py-1 text-sm" wire:key="subject-{{ $subject->id }}">
                            <button type="button" wire:click="openSubject({{ $subject->id }})" class="font-semibold text-ink hover:text-link">{{ $subject->name }}</button>
                            <span class="text-xs text-ink-faint">
                                @if ($semestersOn && $subject->credit_hours !== null)
                                    {{ $subject->code ? $subject->code.' · ' : '' }}{{ rtrim(rtrim((string) $subject->credit_hours, '0'), '.') }} cr ·
                                @endif
                                pass {{ rtrim(rtrim((string) $subject->pass_percent, '0'), '.') }}%
                            </span>
                            <button type="button" wire:click="removeSubject({{ $subject->id }})" wire:confirm="Remove {{ $subject->name }}?" class="ml-1 text-xs text-ink-faint hover:text-danger" aria-label="Remove {{ $subject->name }}">×</button>
                        </span>
                    @endforeach
                </div>
            </x-ui.card>
        @endif
    @endunless


    @if ($classes->isEmpty())
        <x-ui.empty-state title="No classes yet" description="Add your classes (Class 1, Class 2… or your batches). Each starts with one section; add more if a class is split." />
    @else
        <div class="space-y-3" data-classes>
            @foreach ($classes as $class)
                <x-ui.card wire:key="class-{{ $class->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-base font-bold text-ink">
                            {{ $class->name }}
                            @if ($class->inSemesters())
                                <x-ui.badge variant="info" class="ml-1 align-middle">Semesters</x-ui.badge>
                            @endif
                        </h2>
                        @unless ($limited)
                            <div class="flex flex-wrap items-center gap-1">
                                @if ($semestersOn)
                                    <select wire:change="setMode({{ $class->id }}, $event.target.value)" class="rounded-lg border-line-strong bg-surface py-1 text-xs text-ink"
                                        aria-label="How {{ $class->name }} is taught" data-class-mode="{{ $class->id }}">
                                        @foreach (AcademicMode::cases() as $mode)
                                            <option value="{{ $mode->value }}" @selected($class->academic_mode === $mode)>{{ $mode->label() }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                @if ($examsOn && $scales->count() > 1 && ! $class->inSemesters())
                                    <select wire:change="setScale({{ $class->id }}, $event.target.value)" class="rounded-lg border-line-strong bg-surface py-1 text-xs text-ink" aria-label="Grading scale for {{ $class->name }}" data-class-scale="{{ $class->id }}">
                                        <option value="" @selected($class->grading_scale_id === null)>Default grading</option>
                                        @foreach ($scales->where('is_default', false) as $scale)
                                            <option value="{{ $scale->id }}" @selected($class->grading_scale_id === $scale->id)>{{ $scale->name }}</option>
                                        @endforeach
                                    </select>
                                @endif
                                <x-ui.button size="sm" variant="ghost" wire:click="openRename({{ $class->id }})">Rename</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="openSection({{ $class->id }})">Add section</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="removeClass({{ $class->id }})" wire:confirm="Remove {{ $class->name }}?">Remove</x-ui.button>
                            </div>
                        @endunless
                    </div>
                    <ul class="mt-3 divide-y divide-line text-sm">
                        @foreach ($class->sections as $section)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-2" wire:key="section-{{ $section->id }}">
                                <span>
                                    <a href="{{ route('students.index', ['section' => $section->id]) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $section->label() }}</a>
                                    <span class="text-ink-faint">· {{ $section->studying_count }} studying</span>
                                    <span class="block text-xs text-ink-faint">Teachers: {{ $section->teachers->pluck('name')->implode(', ') ?: 'none yet' }}</span>
                                    @if ($section->subjects->isNotEmpty())
                                        <span class="block text-xs text-ink-faint" data-section-subjects="{{ $section->id }}">Subjects: {{ $section->subjects->map(fn ($s) => ($s->subject?->name ?? '').($s->teacher ? ' ('.$s->teacher->name.')' : ''))->implode(', ') }}</span>
                                    @endif
                                </span>
                                @unless ($limited)
                                    <span class="flex gap-1">
                                        <x-ui.button size="sm" variant="secondary" wire:click="openSubjects({{ $section->id }})" data-subjects-of="{{ $section->id }}">Subjects</x-ui.button>
                                        <x-ui.button size="sm" variant="secondary" wire:click="openTeachers({{ $section->id }})" data-teachers="{{ $section->id }}">Teachers</x-ui.button>
                                        @if ($class->sections->count() > 1)
                                            <x-ui.button size="sm" variant="ghost" wire:click="removeSection({{ $section->id }})">Remove</x-ui.button>
                                        @endif
                                    </span>
                                @endunless
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endforeach
        </div>
    @endif

    @include('livewire.classes.partials.modals')
</div>
