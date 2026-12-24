<?php

use App\Actions\Exams;
use App\Enums\AcademicMode;
use App\Models\ClassSection;
use App\Models\Semester;
use App\ReportQueries\AcademicRecord;
use App\Support\ClassScope;
use App\Support\GradePoints;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * A semester's results for one section: each student's credit hours, the
 * semester GPA and the CGPA through it (AcademicRecord). Before publishing
 * the figures are a preview from the marks so far.
 */
new class extends Component
{
    public Semester $semester;

    public string $sectionId = '';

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

    public function with(): array
    {
        $sections = $this->sections();
        $section = $sections->firstWhere('id', (int) $this->sectionId);
        $students = $section?->students()->get() ?? collect();

        return [
            'sections' => $sections,
            'students' => $students,
            'results' => AcademicRecord::forSemester($this->semester, $students->pluck('id')->all()),
        ];
    }
}; ?>

<div data-semester-results>
    @if ($sections->isEmpty())
        <x-ui.empty-state title="No class runs in semesters yet" description="Set a programme to run in semesters under Classes." />
    @else
        <div wire:key="results-section-{{ $semester->id }}-{{ $sectionId }}" class="mb-3 w-full sm:w-72">
            <x-ui.field label="Section" for="results-section">
                <x-ui.select wire:model.live="sectionId" id="results-section">
                    @foreach ($sections as $option)
                        <option value="{{ $option->id }}">{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </div>

        @unless ($semester->isPublished())
            <x-ui.alert variant="info" class="mb-3">A preview from the marks entered so far. Courses without marks are left out until you publish, when they show as I.</x-ui.alert>
        @endunless

        @if ($students->isEmpty())
            <x-ui.empty-state title="Nobody studying in this section" description="Admit students to it under Students." />
        @else
            <x-ui.table :headers="['Student', 'Credit hrs', 'GPA', 'CGPA']" data-results-list>
                @foreach ($students as $student)
                    @php($r = $results[$student->id])
                    <tr wire:key="result-{{ $student->id }}">
                        <td class="px-4 py-2.5 text-sm">
                            <a href="{{ route('students.show', $student) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $student->name }}</a>
                            <span class="block text-xs text-ink-faint">
                                {{ $student->admission_no }}
                                @if ($semester->isPublished() && $r['courses'] > 0)
                                    · <a href="{{ route('students.transcript', $student) }}" class="font-semibold text-link hover:underline">Transcript</a>
                                @endif
                            </span>
                        </td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink-muted">{{ Exams::number($r['credits']) }}<span class="text-xs text-ink-faint"> · {{ $r['courses'] }} courses</span></td>
                        <td class="px-4 py-2.5 text-sm font-semibold tabular-nums" data-gpa="{{ $student->id }}">{{ GradePoints::format($r['gpa']) }}</td>
                        <td class="px-4 py-2.5 text-sm font-semibold tabular-nums" data-cgpa="{{ $student->id }}">{{ GradePoints::format($r['cgpa']) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @endif
</div>
