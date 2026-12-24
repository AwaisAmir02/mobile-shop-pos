<?php

use App\Actions\Exams;
use App\Actions\Semesters;
use App\Livewire\Concerns\Toasts;
use App\Models\CourseRegistration;
use App\Models\Semester;
use App\Support\BranchContext;
use App\Support\ClassScope;
use App\Support\GradePoints;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Semesters (a college with classes taught in semesters): the semesters,
 * newest first, and the college's grade point table. Each semester's
 * courses, marks, results and fees are on its own page (semesters.show).
 * A teacher limited to their own classes opens a semester to enter marks
 * but can't add one or change the table.
 */
new #[Layout('layouts.app')] #[Title('Semesters')] class extends Component
{
    use Toasts;

    public ?int $semesterId = null;
    public string $name = '';
    public string $startsOn = '';
    public string $endsOn = '';

    /** @var list<array{min: string, grade: string, points: string}> */
    public array $gpaBands = [];

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openSemester(?int $id = null): void
    {
        $this->guardManage();
        $semester = $id ? Semester::findOrFail($id) : null;
        $this->semesterId = $semester?->id;
        $this->name = $semester?->name ?? '';
        $this->startsOn = $semester?->starts_on->toDateString() ?? '';
        $this->endsOn = $semester?->ends_on->toDateString() ?? '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'semester-form');
    }

    public function saveSemester(): void
    {
        $this->guardManage();

        try {
            $semester = Semesters::save(Auth::user()->shop_id, ['name' => $this->name, 'starts_on' => $this->startsOn, 'ends_on' => $this->endsOn],
                $this->semesterId ? Semester::findOrFail($this->semesterId) : null);
        } catch (ValidationException $e) {
            $keys = ['name' => 'name', 'starts_on' => 'startsOn', 'ends_on' => 'endsOn'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$keys[$k] ?? $k => $m])->all());

            return;
        }

        if ($this->semesterId === null) {
            $this->redirectRoute('semesters.show', $semester, navigate: true);

            return;
        }

        $this->dispatch('close-modal', name: 'semester-form');
        $this->toastSuccess('Semester saved.');
    }

    public function removeSemester(int $id): void
    {
        $this->guardManage();

        try {
            Semesters::remove(Semester::findOrFail($id));
            $this->toastSuccess('Semester removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openScale(): void
    {
        $this->guardManage();
        $this->gpaBands = collect(GradePoints::bandsFor(Auth::user()->shop))
            ->map(fn ($b) => ['grade' => $b['grade'], 'min' => Exams::number($b['min']), 'points' => number_format($b['points'], 2)])
            ->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'gpa-form');
    }

    public function addBand(): void
    {
        $this->gpaBands[] = ['grade' => '', 'min' => '', 'points' => ''];
    }

    public function saveScale(): void
    {
        $this->guardManage();

        try {
            GradePoints::save(Auth::user()->shop, $this->gpaBands);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'gpa-form');
        $this->toastSuccess('Grade points saved.');
    }

    public function with(): array
    {
        return [
            'semesters' => Semester::query()->orderByDesc('starts_on')->orderByDesc('id')->get(),
            'studentCounts' => CourseRegistration::query()->selectRaw('semester_id, COUNT(DISTINCT student_id) as students')
                ->groupBy('semester_id')->pluck('students', 'semester_id'),
            'bandsNow' => GradePoints::bandsFor(Auth::user()->shop),
            'limited' => ClassScope::limited(Auth::user()),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Semesters, courses, GPA and transcripts">Semesters</x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button wire:click="openSemester" data-add-semester>Add Semester</x-ui.button>
        </div>
    @endunless

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div class="min-w-0 lg:col-span-2">
            @if ($semesters->isEmpty())
                <x-ui.empty-state title="No semesters yet"
                    description="Under Classes, set a programme (BS Computer Science…) to run in semesters and give its courses credit hours.
                        Then add a semester here and register students for their courses." />
            @else
                <x-ui.table :headers="['Semester', 'Students', 'Status', '']" data-semesters>
                    @foreach ($semesters as $semester)
                        <tr wire:key="semester-{{ $semester->id }}">
                            <td class="px-4 py-2.5 text-sm">
                                <a href="{{ route('semesters.show', $semester) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $semester->name }}</a>
                                <span class="block text-xs text-ink-faint">{{ $semester->datesLabel() }}</span>
                            </td>
                            <td class="px-4 py-2.5 text-sm tabular-nums text-ink-muted">{{ (int) ($studentCounts[$semester->id] ?? 0) }}</td>
                            <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$semester->status->variant()">{{ $semester->status->label() }}</x-ui.badge></td>
                            <td class="px-4 py-2.5 text-right text-sm">
                                @unless ($limited)
                                    <span class="inline-flex gap-1">
                                        <x-ui.button size="sm" variant="ghost" wire:click="openSemester({{ $semester->id }})">Edit</x-ui.button>
                                        @if (! isset($studentCounts[$semester->id]))
                                            <x-ui.button size="sm" variant="ghost" wire:click="removeSemester({{ $semester->id }})" wire:confirm="Remove {{ $semester->name }}?">Remove</x-ui.button>
                                        @endif
                                    </span>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card data-grade-points>
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-bold text-ink">Grade points</h2>
                @unless ($limited)
                    <x-ui.button size="sm" variant="ghost" wire:click="openScale" data-edit-gpa>Edit</x-ui.button>
                @endunless
            </div>
            <p class="mt-1 text-xs text-ink-faint">Marks are out of 100. Used only for semester courses; annual classes keep their grading scales.</p>
            <ul class="mt-2 grid grid-cols-2 gap-x-4 text-sm">
                @foreach ($bandsNow as $band)
                    <li class="flex justify-between border-b border-line py-1">
                        <span class="font-semibold text-ink">{{ $band['grade'] }}</span>
                        <span class="tabular-nums text-ink-muted">{{ Exams::number($band['min']) }}+ · {{ number_format($band['points'], 2) }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-2 text-xs text-ink-faint">A repeated course counts once in CGPA, at its better grade. Both attempts show on the transcript.</p>
        </x-ui.card>
    </div>

    <x-ui.modal name="semester-form" max-width="sm">
        <form wire:submit="saveSemester" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $semesterId ? 'Edit semester' : 'Add a semester' }}</h2>
            <x-ui.field label="Name" name="name" for="name"><x-ui.input wire:model="name" id="name" placeholder="Fall 2026, Spring 2027…" /></x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Starts" name="startsOn" for="startsOn"><x-ui.input wire:model="startsOn" id="startsOn" type="date" /></x-ui.field>
                <x-ui.field label="Ends" name="endsOn" for="endsOn"><x-ui.input wire:model="endsOn" id="endsOn" type="date" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'semester-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="gpa-form" max-width="md">
        <form wire:submit="saveScale" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Grade points</h2>
            <p class="text-sm text-ink-muted">
                Each grade starts at a mark out of 100 and gives points out of 4. The 0-point grade is a fail.
                Open semesters are graded with this table when published; published ones keep their grades.
            </p>
            <div class="space-y-2">
                <div class="grid grid-cols-3 gap-2 text-xs font-medium text-ink-muted"><span>Grade</span><span>From marks</span><span>Points</span></div>
                @foreach ($gpaBands as $i => $band)
                    <div class="grid grid-cols-3 gap-2" wire:key="gpa-band-{{ $i }}">
                        <x-ui.input wire:model="gpaBands.{{ $i }}.grade" placeholder="A" aria-label="Grade" />
                        <x-ui.input wire:model="gpaBands.{{ $i }}.min" type="number" min="0" max="100" step="0.01" placeholder="85" aria-label="From marks" />
                        <x-ui.input wire:model="gpaBands.{{ $i }}.points" type="number" min="0" max="4" step="0.01" placeholder="4.00" aria-label="Points" />
                    </div>
                    <x-ui.error :messages="$errors->get('gpaBands.'.$i)" />
                @endforeach
                <x-ui.error :messages="$errors->get('gpaBands')" />
                <button type="button" wire:click="addBand" class="text-sm font-semibold text-link hover:underline">Add a grade</button>
            </div>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'gpa-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
