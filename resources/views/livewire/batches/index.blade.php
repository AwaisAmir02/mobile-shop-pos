<?php

use App\Actions\Batches;
use App\Livewire\Concerns\Toasts;
use App\Models\Batch;
use App\Models\Employee;
use App\Models\Student;
use App\Models\Subject;
use App\Support\ClassScope;
use App\Support\FeeShares;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Batches (Education group P2, academies): each batch's subject, teacher,
 * days and time, monthly fee and the teacher's share %, who is in it, and
 * the Teacher share tab: what each teacher has earned from fees collected in
 * a month (App\Support\FeeShares, the same figure Payroll puts on their
 * payslip as a separate Fee share line). Students join a batch from their
 * own page or here.
 */
new #[Layout('layouts.app')] #[Title('Batches')] class extends Component
{
    use Toasts;

    #[Url(except: 'batches')]
    public string $tab = 'batches';

    #[Url(except: '')]
    public string $batch = '';

    #[Url(except: '')]
    public string $month = '';

    public ?int $editingId = null;
    public string $name = '';
    public string $subjectId = '';
    public string $employeeId = '';
    public string $fee = '';
    public string $share = '';
    /** @var list<string> */
    public array $days = [];
    public string $startsAt = '';
    public string $endsAt = '';
    public bool $active = true;

    public string $joinSearch = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        $this->month = $this->month !== '' ? $this->month : now('Asia/Karachi')->format('Y-m');
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openBatch(?int $id = null): void
    {
        $this->guardManage();
        $batch = $id ? Batch::findOrFail($id) : null;
        $this->editingId = $batch?->id;
        $this->name = $batch?->name ?? '';
        $this->subjectId = (string) $batch?->subject_id;
        $this->employeeId = (string) $batch?->employee_id;
        $this->fee = $batch ? (string) (0 + $batch->monthly_fee) : '';
        $this->share = $batch && (float) $batch->share_percent > 0 ? (string) (0 + $batch->share_percent) : '';
        $this->days = array_map('strval', $batch?->days ?? []);
        $this->startsAt = $batch?->starts_at ? substr((string) $batch->starts_at, 0, 5) : '';
        $this->endsAt = $batch?->ends_at ? substr((string) $batch->ends_at, 0, 5) : '';
        $this->active = $batch?->is_active ?? true;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'batch-form');
    }

    public function saveBatch(): void
    {
        $this->guardManage();

        try {
            $saved = Batches::save(Auth::user()->shop_id, [
                'name' => $this->name, 'subject_id' => $this->subjectId ?: null, 'employee_id' => $this->employeeId ?: null, 'monthly_fee' => $this->fee,
                'share_percent' => $this->share === '' ? 0 : $this->share, 'days' => array_map('intval', $this->days), 'starts_at' => $this->startsAt, 'ends_at' => $this->endsAt, 'is_active' => $this->active,
            ], $this->editingId ? Batch::findOrFail($this->editingId) : null);
        } catch (ValidationException $e) {
            $map = ['monthly_fee' => 'fee', 'share_percent' => 'share', 'employee_id' => 'employeeId', 'subject_id' => 'subjectId', 'starts_at' => 'startsAt'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$map[$k] ?? $k => $m])->all());

            return;
        }

        $this->batch = (string) $saved->id;
        $this->dispatch('close-modal', name: 'batch-form');
        $this->toastSuccess('Batch saved.');
    }

    public function removeBatch(int $id): void
    {
        $this->guardManage();

        try {
            Batches::remove(Batch::findOrFail($id));
            $this->batch = '';
            $this->toastSuccess('Batch removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function join(int $studentId): void
    {
        $this->guardManage();

        try {
            Batches::enroll(Batch::findOrFail((int) $this->batch), Student::findOrFail($studentId), now('Asia/Karachi')->startOfMonth()->toDateString());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->joinSearch = '';
        $this->toastSuccess('Added from this month.');
    }

    public function leave(int $studentId): void
    {
        $this->guardManage();
        Batches::leave(Batch::findOrFail((int) $this->batch), Student::findOrFail($studentId), now('Asia/Karachi')->toDateString());
        $this->toastSuccess('Taken out. This month is still billed.');
    }

    public function with(): array
    {
        $mine = ClassScope::batchIdsFor(Auth::user());
        $batches = Batch::query()->with(['subject', 'teacher'])->when($mine !== null, fn ($q) => $q->whereIn('id', $mine))->withCount('students')->orderByDesc('is_active')->orderBy('name')->get();
        $current = $batches->firstWhere('id', (int) $this->batch) ?? $batches->first();
        $first = CarbonImmutable::createFromFormat('!Y-m', preg_match('/^\d{4}-\d{2}$/', $this->month) ? $this->month : now('Asia/Karachi')->format('Y-m'));
        $shares = $this->tab === 'share' ? (new FeeShares)->byTeacher(Auth::user()->shop_id, $first->toDateString(), $first->endOfMonth()->toDateString()) : collect();
        $limited = ClassScope::limited(Auth::user());

        return [
            'limited' => $limited,
            'batches' => $batches,
            'current' => $current,
            'members' => $current ? $current->students()->get() : collect(),
            'matches' => $current && ! $limited && mb_strlen($this->joinSearch) >= 2
                ? Student::query()->where('status', \App\Enums\StudentStatus::Active->value)->where(fn ($q) => $q->where('name', 'like', '%'.$this->joinSearch.'%')->orWhere('admission_no', $this->joinSearch))
                    ->whereNotIn('id', $current->students()->pluck('students.id'))->orderBy('name')->limit(8)->get()
                : collect(),
            'subjects' => Subject::query()->orderBy('sort_order')->orderBy('name')->get(),
            'teachers' => Employee::query()->where('is_active', true)->orderBy('name')->get(),
            'shares' => $limited ? $shares->whereIn('employee_id', Employee::query()->where('user_id', Auth::id())->pluck('id'))->values() : $shares,
            'staff' => Employee::query()->get()->keyBy('id'),
            'monthLabel' => $first->format('F Y'),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Subjects, teachers, fees and the teachers' share of fees collected">Batches</x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button wire:click="openBatch" data-add-batch>Add Batch</x-ui.button>
        </div>
    @endunless

    <div class="mb-4 inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="View">
        @foreach (['batches' => 'Batches', 'share' => 'Teacher share'] as $value => $label)
            <button type="button" wire:click="$set('tab', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $tab === $value, 'text-ink-faint hover:text-ink' => $tab !== $value])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'share')
        <x-ui.field label="Month" for="shareMonth" class="mb-4 w-44"><x-ui.input wire:model.live="month" id="shareMonth" type="month" /></x-ui.field>
        @if ($shares->isEmpty())
            <x-ui.empty-state title="No fee share for {{ $monthLabel }}" description="A teacher earns their share when families pay fees for their batches (or, if Fee Setup says so, for tuition)." />
        @else
            <x-ui.table :headers="['Teacher', 'Fees collected that count', 'Share']" data-fee-shares>
                @foreach ($shares as $row)
                    <tr wire:key="share-{{ $row['employee_id'] }}">
                        <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $staff->get($row['employee_id'])?->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($row['base'], 2) }}</td>
                        <td class="px-4 py-2.5 text-sm font-semibold tabular-nums">Rs {{ number_format($row['share'], 2) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="mt-2 text-xs text-ink-faint">Counted in the month each payment arrives. Payroll adds it to the teacher's payslip as Fee share; a payment reversed after a payslip is paid comes off the next one.</p>
        @endif
    @elseif ($batches->isEmpty())
        <x-ui.empty-state title="{{ $limited ? 'No batches of yours' : 'No batches yet' }}" description="{{ $limited ? 'Batches you teach appear here.' : 'Add a batch: its subject, teacher, days, monthly fee and the teacher\'s share.' }}" />
    @else
        <div class="grid gap-4 lg:grid-cols-3">
            <x-ui.card :padding="false">
                <ul class="divide-y divide-line text-sm" data-batches>
                    @foreach ($batches as $b)
                        <li wire:key="batch-{{ $b->id }}">
                            <button type="button" wire:click="$set('batch', '{{ $b->id }}')" @class(['block w-full px-5 py-2.5 text-left', 'bg-surface-sunken/70' => $current?->id === $b->id])>
                                <span class="font-semibold {{ $b->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $b->name }}</span>
                                <span class="block text-xs text-ink-faint">{{ $b->subject?->name }}{{ $b->teacher ? ' · '.$b->teacher->name : '' }} · {{ $b->students_count }} {{ str('student')->plural($b->students_count) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>

            @if ($current)
                <div class="space-y-3 lg:col-span-2">
                    <x-ui.card>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-base font-bold text-ink">{{ $current->name }}</h2>
                            @unless ($limited)
                                <span class="flex gap-1">
                                    <x-ui.button size="sm" variant="ghost" wire:click="openBatch({{ $current->id }})">Edit</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="removeBatch({{ $current->id }})" wire:confirm="Remove {{ $current->name }}?">Remove</x-ui.button>
                                </span>
                            @endunless
                        </div>
                        <p class="mt-1 text-sm text-ink-muted">Rs {{ number_format((float) $current->monthly_fee, 0) }} a month{{ (float) $current->share_percent > 0 ? ' · teacher\'s share '.(0 + $current->share_percent).'%' : '' }}{{ $current->scheduleLabel() !== '' ? ' · '.$current->scheduleLabel() : '' }}</p>
                    </x-ui.card>

                    @unless ($limited)
                        <div class="relative">
                            <x-ui.input wire:model.live.debounce.300ms="joinSearch" placeholder="Add a student: name or admission no." aria-label="Add a student" data-join-search />
                            @foreach ($matches as $match)
                                <button type="button" wire:click="join({{ $match->id }})" class="mt-1 block w-full rounded-lg border border-line px-3 py-2 text-left text-sm hover:border-line-strong">{{ $match->name }} <span class="text-ink-faint">· {{ $match->admission_no }}</span></button>
                            @endforeach
                        </div>
                    @endunless

                    @if ($members->isEmpty())
                        <x-ui.empty-state title="No one in this batch yet" description="Add students here or from their own page." />
                    @else
                        <x-ui.card :padding="false">
                            <ul class="divide-y divide-line text-sm" data-batch-members>
                                @foreach ($members as $student)
                                    <li class="flex items-center justify-between gap-2 px-5 py-2" wire:key="member-{{ $student->id }}">
                                        <span><a href="{{ route('students.show', $student) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $student->name }}</a> <span class="text-ink-faint">· since {{ \Carbon\Carbon::parse($student->pivot->joined_on)->format('M Y') }}</span></span>
                                        @unless ($limited)
                                            <x-ui.button size="sm" variant="ghost" wire:click="leave({{ $student->id }})" wire:confirm="Take {{ $student->name }} out of {{ $current->name }}?">Leave</x-ui.button>
                                        @endunless
                                    </li>
                                @endforeach
                            </ul>
                        </x-ui.card>
                    @endif
                </div>
            @endif
        </div>
    @endif

    <x-ui.modal name="batch-form" max-width="lg">
        <form wire:submit="saveBatch" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit batch' : 'Add a batch' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Batch name" name="name" for="batchName" class="sm:col-span-2"><x-ui.input wire:model="name" id="batchName" placeholder="MDCAT Physics evening" /></x-ui.field>
                <x-ui.field label="Subject" name="subjectId" for="batchSubject">
                    <x-ui.select wire:model="subjectId" id="batchSubject"><option value="">—</option>@foreach ($subjects as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</x-ui.select>
                </x-ui.field>
                <x-ui.field label="Teacher" name="employeeId" for="batchTeacher">
                    <x-ui.select wire:model="employeeId" id="batchTeacher"><option value="">—</option>@foreach ($teachers as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</x-ui.select>
                </x-ui.field>
                <x-ui.field label="Monthly fee (Rs)" name="fee" for="batchFee"><x-ui.input wire:model="fee" id="batchFee" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Teacher's share %" name="share" for="batchShare" help="Of the fees collected for it"><x-ui.input wire:model="share" id="batchShare" type="number" min="0" max="100" step="0.01" /></x-ui.field>
                <x-ui.field label="Starts" name="startsAt" for="batchStarts" help="Optional"><x-ui.input wire:model="startsAt" id="batchStarts" type="time" /></x-ui.field>
                <x-ui.field label="Ends" name="endsAt" for="batchEnds" help="Optional"><x-ui.input wire:model="endsAt" id="batchEnds" type="time" /></x-ui.field>
            </div>
            <div>
                <p class="text-sm font-medium text-ink-muted">Days</p>
                <div class="mt-1 flex flex-wrap gap-3">
                    @foreach (\App\Models\Batch::DAYS as $number => $label)
                        <x-ui.checkbox wire:model="days" value="{{ $number }}" :label="$label" />
                    @endforeach
                </div>
            </div>
            @if ($editingId)
                <x-ui.checkbox wire:model="active" value="1" label="Running (off: no fee is billed for it)" />
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'batch-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
