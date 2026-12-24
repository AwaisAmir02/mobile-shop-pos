<?php

use App\Actions\Semesters;
use App\Enums\CourseStatus;
use App\Enums\EducationTool;
use App\Livewire\Concerns\Toasts;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Support\BranchContext;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * One semester: who takes which course (semesters.courses), marks per
 * course (semesters.marks), GPA and CGPA per student (semesters.results)
 * and the semester's fee vouchers (semesters.fees, for staff who handle
 * fees). Publishing grades every course and puts the semester on
 * transcripts; reopening takes it off again for a correction.
 */
new #[Layout('layouts.app')] #[Title('Semester')] class extends Component
{
    use Toasts;

    public Semester $semester;

    #[Url]
    public string $tab = 'courses';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(Semester $semester): void
    {
        $this->semester = $semester;

        if (! in_array($this->tab, $this->tabs(), true)) {
            $this->tab = 'courses';
        }
    }

    /** @return list<string> */
    protected function tabs(): array
    {
        $fees = Auth::user()->shop->usesTool(EducationTool::Fees) && Auth::user()->hasAccessTo('fee-vouchers');

        return array_values(array_filter(['courses', 'marks', 'results', $fees ? 'fees' : null]));
    }

    public function publish(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);

        try {
            $incomplete = Semesters::publish($this->semester, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->semester->refresh();
        $this->toastSuccess($incomplete > 0 ? 'Published. '.$incomplete.' course(s) had no marks and show as I (incomplete).' : 'Results published.');
        $this->dispatch('semester-changed');
    }

    public function reopen(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);

        try {
            Semesters::reopen($this->semester);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->semester->refresh();
        $this->toastSuccess('Reopened. It is out of CGPA and transcripts until you publish again.');
        $this->dispatch('semester-changed');
    }

    public function with(): array
    {
        $missing = $this->semester->isPublished() ? 0 : CourseRegistration::query()->where('semester_id', $this->semester->id)
            ->where('status', CourseStatus::Registered->value)->whereNull('marks')->count();

        return [
            'tabs' => $this->tabs(),
            'limited' => ClassScope::limited(Auth::user()),
            'missing' => $missing,
            'labels' => ['courses' => 'Courses', 'marks' => 'Marks', 'results' => 'Results', 'fees' => 'Fees'],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('semesters.index') }}" back-label="Semesters" subtitle="{{ $semester->datesLabel() }}">
            {{ $semester->name }}
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2">
            <x-ui.badge :variant="$semester->status->variant()" data-semester-status>{{ $semester->status->label() }}</x-ui.badge>
            @if ($missing > 0)
                <span class="text-xs text-ink-faint">{{ $missing }} course mark(s) still to enter</span>
            @endif
        </div>
        @unless ($limited)
            <div class="flex gap-2" data-page-actions>
                @if ($semester->isPublished())
                    <x-ui.button variant="secondary" wire:click="reopen" data-reopen
                        wire:confirm="Reopen {{ $semester->name }}? It leaves CGPA and transcripts until published again.">Reopen</x-ui.button>
                @else
                    <x-ui.button wire:click="publish" wire:confirm="Publish {{ $semester->name }}? Grades are fixed and count in CGPA and transcripts." data-publish>Publish results</x-ui.button>
                @endif
            </div>
        @endunless
    </div>

    <nav class="mb-4 flex gap-1 overflow-x-auto border-b border-line" aria-label="Semester sections">
        @foreach ($tabs as $name)
            <button type="button" wire:click="$set('tab', '{{ $name }}')"
                class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-semibold {{ $tab === $name ? 'border-primary text-ink' : 'border-transparent text-ink-muted hover:text-ink' }}"
                data-tab="{{ $name }}">{{ $labels[$name] }}</button>
        @endforeach
    </nav>

    <div wire:key="semester-tab-{{ $tab }}-{{ $semester->status->value }}">
        @if ($tab === 'courses')
            <livewire:semesters.courses :semester="$semester" />
        @elseif ($tab === 'marks')
            <livewire:semesters.marks :semester="$semester" />
        @elseif ($tab === 'results')
            <livewire:semesters.results :semester="$semester" />
        @elseif ($tab === 'fees')
            <livewire:semesters.fees :semester="$semester" />
        @endif
    </div>
</div>
