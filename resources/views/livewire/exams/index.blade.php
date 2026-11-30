<?php

use App\Actions\Exams;
use App\Actions\GradingScales;
use App\Livewire\Concerns\Toasts;
use App\Models\Exam;
use App\Models\GradingScale;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Exams (Education group P2): the school's exams and tests, newest first,
 * and its grading scales (one default, and any a class uses instead). Each
 * exam's papers, marks and results are on its own page (exams.show). A
 * teacher limited to their own classes opens exams to enter marks but
 * can't add them or change the grading.
 */
new #[Layout('layouts.app')] #[Title('Exams')] class extends Component
{
    use Toasts;

    public string $examName = '';
    public string $examHeldOn = '';

    public ?int $scaleId = null;
    public string $scaleName = '';
    public bool $scaleDefault = false;
    /** @var list<array{min: string, grade: string, remark: string}> */
    public array $bands = [];

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openExam(): void
    {
        $this->guardManage();
        $this->examName = '';
        $this->examHeldOn = now('Asia/Karachi')->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'exam-form');
    }

    public function createExam(): void
    {
        $this->guardManage();

        try {
            $exam = Exams::create(Auth::user()->shop_id, $this->examName, $this->examHeldOn ?: null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'name' ? 'examName' : 'examHeldOn' => $m])->all());

            return;
        }

        $this->redirectRoute('exams.show', $exam, navigate: true);
    }

    public function openScale(?int $id = null): void
    {
        $this->guardManage();
        $scale = $id ? GradingScale::findOrFail($id) : null;
        $this->scaleId = $scale?->id;
        $this->scaleName = $scale?->name ?? '';
        $this->scaleDefault = $scale?->is_default ?? false;
        $this->bands = collect($scale?->sortedBands() ?? GradingScale::STARTER)
            ->map(fn ($b) => ['min' => rtrim(rtrim((string) $b['min'], '0'), '.') ?: '0', 'grade' => $b['grade'], 'remark' => $b['remark']])->values()->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'scale-form');
    }

    public function addBand(): void
    {
        $this->bands[] = ['min' => '', 'grade' => '', 'remark' => ''];
    }

    public function saveScale(): void
    {
        $this->guardManage();

        try {
            GradingScales::save(Auth::user()->shop_id, $this->scaleName, $this->bands, $this->scaleDefault, $this->scaleId ? GradingScale::findOrFail($this->scaleId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'name' ? 'scaleName' : $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'scale-form');
        $this->toastSuccess('Grading scale saved.');
    }

    public function removeScale(int $id): void
    {
        $this->guardManage();

        try {
            GradingScales::remove(GradingScale::findOrFail($id));
            $this->toastSuccess('Removed. Classes that used it now use the default.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        return [
            'exams' => Exam::query()->withCount('papers')->orderByDesc('held_on')->orderByDesc('id')->limit(100)->get(),
            'scales' => GradingScale::query()->orderByDesc('is_default')->orderBy('name')->get(),
            'limited' => ClassScope::limited(Auth::user()),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Exams and tests, marks, results and report cards">Exams</x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button wire:click="openExam" data-add-exam>Add Exam</x-ui.button>
        </div>
    @endunless

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($exams->isEmpty())
                <x-ui.empty-state title="No exams yet" description="Add an exam (Mid-term, Monthly test…), then its papers and marks." />
            @else
                <x-ui.table :headers="['Exam', 'Papers', 'Status']" data-exams>
                    @foreach ($exams as $exam)
                        <tr wire:key="exam-{{ $exam->id }}">
                            <td class="px-4 py-2.5 text-sm"><a href="{{ route('exams.show', $exam) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $exam->name }}</a><span class="block text-xs text-ink-faint">{{ $exam->held_on?->format('d M Y') }}</span></td>
                            <td class="px-4 py-2.5 text-sm tabular-nums text-ink-muted">{{ $exam->papers_count }}</td>
                            <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$exam->isPublished() ? 'success' : 'neutral'">{{ $exam->status->label() }}</x-ui.badge></td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card>
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-bold text-ink">Grading</h2>
                @unless ($limited)
                    <x-ui.button size="sm" variant="ghost" wire:click="openScale" data-add-scale>Add scale</x-ui.button>
                @endunless
            </div>
            <p class="mt-1 text-xs text-ink-faint">Grades go by percentage. Passing goes by each paper's pass mark: failing any one paper fails the result.</p>
            <ul class="mt-2 divide-y divide-line text-sm" data-scales>
                @forelse ($scales as $scale)
                    <li class="py-2" wire:key="scale-{{ $scale->id }}">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-semibold text-ink">{{ $scale->name }}{{ $scale->is_default ? ' (default)' : '' }}</span>
                            @unless ($limited)
                                <span class="flex gap-1">
                                    <x-ui.button size="sm" variant="ghost" wire:click="openScale({{ $scale->id }})">Edit</x-ui.button>
                                    @unless ($scale->is_default)
                                        <x-ui.button size="sm" variant="ghost" wire:click="removeScale({{ $scale->id }})" wire:confirm="Remove {{ $scale->name }}?">Remove</x-ui.button>
                                    @endunless
                                </span>
                            @endunless
                        </div>
                        <span class="block text-xs text-ink-faint">{{ collect($scale->sortedBands())->map(fn ($b) => $b['grade'].' '.rtrim(rtrim((string) $b['min'], '0'), '.').'%+')->implode(' · ') }}</span>
                    </li>
                @empty
                    <li class="py-2 text-ink-faint">The standard scale is used until you add one.</li>
                @endforelse
            </ul>
            <p class="mt-2 text-xs text-ink-faint">A class can use another scale: choose it under Classes.</p>
        </x-ui.card>
    </div>

    <x-ui.modal name="exam-form" max-width="sm">
        <form wire:submit="createExam" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Add an exam</h2>
            <x-ui.field label="Name" name="examName" for="examName"><x-ui.input wire:model="examName" id="examName" placeholder="Mid-term 2026, November test…" /></x-ui.field>
            <x-ui.field label="Held on" name="examHeldOn" for="examHeldOn" help="Optional"><x-ui.input wire:model="examHeldOn" id="examHeldOn" type="date" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'exam-form' })">Cancel</x-ui.button><x-ui.button type="submit">Add</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="scale-form" max-width="lg">
        <form wire:submit="saveScale" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $scaleId ? 'Edit grading scale' : 'Add a grading scale' }}</h2>
            <x-ui.field label="Name" name="scaleName" for="scaleName"><x-ui.input wire:model="scaleName" id="scaleName" placeholder="Primary, Matric board…" /></x-ui.field>
            <div class="space-y-2">
                <p class="text-sm font-medium text-ink-muted">Grade, from this % up</p>
                @foreach ($bands as $i => $band)
                    <div class="grid grid-cols-[5rem_6rem_1fr] gap-2" wire:key="band-{{ $scaleId }}-{{ $i }}">
                        <x-ui.input wire:model="bands.{{ $i }}.grade" placeholder="A+" aria-label="Grade" />
                        <x-ui.input wire:model="bands.{{ $i }}.min" type="number" min="0" max="100" step="0.01" placeholder="80" aria-label="From %" />
                        <x-ui.input wire:model="bands.{{ $i }}.remark" placeholder="Remark (optional)" aria-label="Remark" />
                    </div>
                    <x-ui.error :messages="$errors->get('bands.'.$i)" />
                @endforeach
                <x-ui.error :messages="$errors->get('bands')" />
                <button type="button" wire:click="addBand" class="text-sm font-semibold text-link hover:underline">Add a grade</button>
            </div>
            <x-ui.checkbox wire:model="scaleDefault" value="1" label="The school's default" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'scale-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
