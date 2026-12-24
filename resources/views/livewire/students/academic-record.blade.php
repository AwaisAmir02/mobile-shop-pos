<?php

use App\Actions\Exams;
use App\Actions\SemesterFees;
use App\Models\Student;
use App\ReportQueries\AcademicRecord;
use App\Support\GradePoints;
use Livewire\Volt\Component;

/**
 * A semester student's academic record on their page: each published
 * semester's courses, grades, GPA and the CGPA, with the transcript to print.
 * A repeated course's attempt that CGPA doesn't count is greyed.
 */
new class extends Component
{
    public Student $student;

    public function with(): array
    {
        return ['record' => AcademicRecord::forStudent($this->student)];
    }
}; ?>

<div>
<x-ui.card data-academic-record>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-base font-bold text-ink">Academic record</h2>
        <div class="flex items-center gap-3">
            <span class="text-sm text-ink-muted">CGPA <span class="font-bold text-ink" data-student-cgpa>{{ GradePoints::format($record['cgpa']) }}</span>
                · {{ Exams::number($record['earned']) }} of {{ Exams::number($record['attempted']) }} credit hrs earned</span>
            @if ($record['semesters'] !== [])
                <x-ui.button size="sm" variant="secondary" href="{{ route('students.transcript', $student) }}" data-transcript>Transcript</x-ui.button>
            @endif
        </div>
    </div>

    @forelse ($record['semesters'] as $entry)
        <div class="mt-4" wire:key="ar-{{ $entry['semester']->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-line pb-1">
                <h3 class="text-sm font-bold text-ink">{{ $entry['semester']->name }}</h3>
                <span class="text-xs text-ink-muted">{{ SemesterFees::hoursLabel($entry['registered']) }} · GPA <b class="text-ink">{{ GradePoints::format($entry['gpa']) }}</b>
                    · CGPA <b class="text-ink">{{ GradePoints::format($entry['cgpa']) }}</b></span>
            </div>
            <ul class="divide-y divide-line text-sm">
                @foreach ($entry['courses'] as $course)
                    <li class="flex justify-between gap-2 py-1.5 {{ $course['superseded'] ? 'text-ink-faint' : '' }}">
                        <span>{{ $course['row']->subject?->courseLabel() }}{{ $course['row']->is_repeat ? ' (repeat)' : '' }}{{ $course['superseded'] ? ' · not counted' : '' }}</span>
                        <span class="tabular-nums">{{ $course['row']->gradeLabel() }}{{ $course['row']->counts() ? ' · '.number_format((float) $course['row']->grade_points, 2) : '' }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @empty
        <p class="mt-2 text-sm text-ink-faint">No published semester results yet.</p>
    @endforelse
</x-ui.card>
</div>
