<?php

use App\Actions\CapacityLoad;
use App\Actions\WorkCentres;
use App\Enums\CompanyTool;
use App\Enums\ServiceTradeTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\WorkCentre;
use App\Models\WorkCentreClosure;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** The machine and line register that capacity and maintenance share: who runs each, and the days they or the factory are shut. */
new #[Layout('layouts.app')] #[Title('Work Centres')] class extends Component
{
    use Toasts;

    public const WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public ?int $editingId = null;
    public string $code = '';
    public string $name = '';
    public string $hoursPerDay = '8';

    /** @var list<string> */
    public array $workingDays = ['1', '2', '3', '4', '5', '6'];

    public string $crew = '1';
    public string $headcount = '';
    public string $note = '';

    /** @var list<string> */
    public array $staffIds = [];

    public string $closeCentreId = '';
    public string $closedOn = '';
    public string $closeReason = '';

    public function mount(): void
    {
        abort_unless(CapacityLoad::enabled(Auth::user()->shop) || Auth::user()->shop->usesTool(CompanyTool::Maintenance), 404);
        $this->closedOn = BatchExpiry::today();
    }

    public function openForm(?int $id = null): void
    {
        $centre = $id !== null ? WorkCentre::with('staff')->findOrFail($id) : null;
        $this->editingId = $centre?->id;
        $this->code = (string) $centre?->code;
        $this->name = (string) $centre?->name;
        $this->hoursPerDay = $centre !== null ? rtrim(rtrim(number_format($centre->hours_per_day, 2, '.', ''), '0'), '.') : '8';
        $this->workingDays = array_map('strval', $centre?->working_days ?? [1, 2, 3, 4, 5, 6]);
        $this->crew = (string) ($centre?->crew ?? 1);
        $this->headcount = (string) $centre?->headcount;
        $this->note = (string) $centre?->note;
        $this->staffIds = array_map('strval', $centre?->staff->modelKeys() ?? []);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'centre-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $centre = $this->editingId !== null ? WorkCentre::findOrFail($this->editingId) : null;
        $saved = WorkCentres::save(Auth::user()->shop_id, $centre, [
            'code' => $this->code, 'name' => $this->name, 'hoursPerDay' => $this->hoursPerDay, 'workingDays' => $this->workingDays,
            'crew' => $this->crew, 'headcount' => $this->headcount, 'note' => $this->note,
        ]);

        if ($this->recordsAttendance()) {
            WorkCentres::assignStaff($saved, $this->staffIds);
        }

        $this->dispatch('close-modal', name: 'centre-form');
        $this->toastSuccess($centre ? 'Saved.' : 'Added.');
    }

    public function archive(int $id): void
    {
        try {
            WorkCentres::archive(WorkCentre::findOrFail($id));
            $this->toastSuccess('Archived.');
        } catch (ValidationException $e) {
            $this->toastError($e->validator->errors()->first());
        }
    }

    public function close(): void
    {
        $this->resetErrorBag();
        $centre = $this->closeCentreId !== '' ? WorkCentre::findOrFail((int) $this->closeCentreId) : null;
        WorkCentres::close(Auth::user()->shop_id, $centre, $this->closedOn, $this->closeReason);
        $this->reset('closeReason');
        $this->toastSuccess('Marked as shut.');
    }

    public function reopen(int $id): void
    {
        WorkCentreClosure::findOrFail($id)->delete();
    }

    protected function recordsAttendance(): bool
    {
        return Auth::user()->shop->usesTool(ServiceTradeTool::StaffAttendance);
    }

    public function with(): array
    {
        $attendance = $this->recordsAttendance();

        return [
            'module' => CapacityLoad::enabled(Auth::user()->shop) ? 'capacity' : 'maintenance',
            'centres' => WorkCentre::query()->active()->withCount('staff')->orderBy('code')->get(),
            'weekdays' => self::WEEKDAYS,
            'attendance' => $attendance,
            'employees' => $attendance ? Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'closures' => WorkCentreClosure::query()->with('workCentre')->where('closed_on', '>=', BatchExpiry::today())->orderBy('closed_on')->limit(100)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Your machines and lines: what each can do in a day">Work Centres</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs :module="$module" label="Machine sections" />

    <div class="mb-4 flex justify-end"><x-ui.button wire:click="openForm" data-new-centre>New Work Centre</x-ui.button></div>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($centres->isEmpty())
                <x-ui.empty-state title="No work centres yet" description="Add each machine or line that work goes through, like CNC-1 or Paint line, with the hours it runs." />
            @else
                <x-ui.table stack :headers="['Work centre', 'Hours a day', 'Days', 'People', '']" data-centres>
                    @foreach ($centres as $centre)
                        <tr wire:key="centre-{{ $centre->id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $centre->code }}<span class="block text-xs font-normal text-ink-faint">{{ $centre->name }}</span></td>
                            <td data-label="Hours a day" class="px-4 py-2.5 text-sm text-ink-muted">{{ rtrim(rtrim(number_format($centre->hours_per_day, 2), '0'), '.') }}</td>
                            <td data-label="Days" class="px-4 py-2.5 text-sm text-ink-muted">{{ collect($centre->working_days)->map(fn ($day) => $weekdays[$day] ?? '')->implode(' ') }}</td>
                            <td data-label="People" class="px-4 py-2.5 text-sm text-ink-muted">
                                {{ $centre->crew }} needed
                                <span class="block whitespace-nowrap text-xs text-ink-faint">{{ $attendance && $centre->staff_count > 0 ? $centre->staff_count.' named, from attendance' : $centre->usualPeople().' usually on it' }}</span>
                            </td>
                            <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                                <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $centre->id }})">Edit</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="archive({{ $centre->id }})" confirm="Archive {{ $centre->code }}?">Archive</x-ui.button>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Shut days" description="Holidays for the whole factory, or one machine down" data-closures>
            <form wire:submit="close" class="space-y-3 p-4">
                <x-ui.field label="What" name="closeCentreId" for="closeCentre">
                    <select wire:model="closeCentreId" id="closeCentre" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">The whole factory</option>
                        @foreach ($centres as $centre)
                            <option value="{{ $centre->id }}">{{ $centre->label() }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Day" name="closedOn" for="closedOn"><x-ui.input wire:model="closedOn" id="closedOn" type="date" /></x-ui.field>
                <x-ui.field label="Why" name="closeReason" for="closeReason" help="Optional, like Eid"><x-ui.input wire:model="closeReason" id="closeReason" maxlength="120" /></x-ui.field>
                <x-ui.button type="submit" size="sm">Mark as shut</x-ui.button>
            </form>
            @if ($closures->isNotEmpty())
                <ul class="divide-y divide-line border-t border-line text-sm">
                    @foreach ($closures as $closure)
                        <li class="flex justify-between gap-2 px-4 py-2" wire:key="closure-{{ $closure->id }}">
                            <span class="text-ink">{{ $closure->closed_on->format('D d M') }} · {{ $closure->workCentre?->code ?? 'Whole factory' }}{{ $closure->reason ? ' · '.$closure->reason : '' }}</span>
                            <button type="button" wire:click="reopen({{ $closure->id }})" class="text-xs text-ink-faint hover:text-danger">Remove</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="centre-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-centre-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit work centre' : 'New work centre' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Code" name="code" for="centreCode" help="Short, like CNC-1"><x-ui.input wire:model="code" id="centreCode" maxlength="30" /></x-ui.field>
                <x-ui.field label="Name" name="name" for="centreName"><x-ui.input wire:model="name" id="centreName" maxlength="100" /></x-ui.field>
                <x-ui.field label="Hours a day" name="hoursPerDay" for="centreHours"><x-ui.input wire:model="hoursPerDay" id="centreHours" type="number" min="0" max="24" step="0.25" /></x-ui.field>
                <x-ui.field label="People needed to run it" name="crew" for="centreCrew"><x-ui.input wire:model="crew" id="centreCrew" type="number" min="1" step="1" /></x-ui.field>
            </div>
            <x-ui.field label="Days it works" name="workingDays">
                <div class="flex flex-wrap gap-3">
                    @foreach ($weekdays as $number => $day)
                        <label class="flex items-center gap-1.5 text-sm text-ink"><input type="checkbox" wire:model="workingDays" value="{{ $number }}" class="rounded border-line-strong text-link focus:ring-link" /> {{ $day }}</label>
                    @endforeach
                </div>
            </x-ui.field>
            @if ($attendance)
                <x-ui.field label="Who runs it" name="staffIds" help="Their attendance sets how many are on it each day. Name no one to use the number below.">
                    <div class="grid max-h-40 grid-cols-2 gap-2 overflow-y-auto">
                        @forelse ($employees as $employee)
                            <label class="flex items-center gap-1.5 text-sm text-ink"><input type="checkbox" wire:model="staffIds" value="{{ $employee->id }}" class="rounded border-line-strong text-link focus:ring-link" /> {{ $employee->name }}</label>
                        @empty
                            <p class="col-span-2 text-sm text-ink-muted" data-no-employees>No staff added yet. Add them under Payroll, Employees to name who runs it.</p>
                        @endforelse
                    </div>
                </x-ui.field>
            @endif
            <x-ui.field label="People usually on it" name="headcount" for="centreHeadcount" help="Optional; the people needed if blank. Fewer means it works that share of its hours.">
                <x-ui.input wire:model="headcount" id="centreHeadcount" type="number" min="0" step="1" />
            </x-ui.field>
            <x-ui.field label="Note" name="note" for="centreNote" help="Optional"><x-ui.input wire:model="note" id="centreNote" maxlength="255" /></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'centre-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
