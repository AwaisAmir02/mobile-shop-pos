<?php

use App\Actions\CateringCrew;
use App\Enums\CateringEquipmentSource;
use App\Enums\CateringStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CateringEvent;
use App\Models\CateringEventEquipment;
use App\Models\Employee;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Running one catering event (catering.show, App\Actions\CateringCrew): its
 * staff and when they arrive, the equipment it takes (own or rented), and
 * the timings of the day, all printed on the event sheet.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $eventId;

    /** @var list<array{employee_id: string, name: string, role: string, arrive_at: string, cost: string}> */
    public array $staff = [];
    /** @var list<array{id: string, item: string, quantity: string, source: string, supplier: string, cost: string}> */
    public array $equipment = [];
    /** @var list<array{time: string, what: string}> */
    public array $schedule = [];

    public function mount(CateringEvent $event): void
    {
        $this->eventId = $event->id;
    }

    protected function event(): CateringEvent
    {
        return CateringEvent::with(['staff', 'equipment'])->findOrFail($this->eventId);
    }

    public function editStaff(): void
    {
        $this->resetErrorBag();
        $this->staff = $this->event()->staff->map(fn ($p) => [
            'employee_id' => (string) $p->employee_id, 'name' => $p->name, 'role' => (string) $p->role, 'arrive_at' => (string) $p->arrive_at,
            'cost' => $p->cost !== null ? (string) (0 + $p->cost) : '',
        ])->all() ?: [$this->blankStaff()];
        $this->dispatch('open-modal', name: 'catering-staff');
    }

    public function addStaff(): void
    {
        $this->staff[] = $this->blankStaff();
    }

    protected function blankStaff(): array
    {
        return ['employee_id' => '', 'name' => '', 'role' => '', 'arrive_at' => '', 'cost' => ''];
    }

    public function saveStaff(): void
    {
        $this->save(fn () => CateringCrew::saveStaff($this->event(), $this->staff), 'catering-staff', 'Staff saved.');
    }

    public function editEquipment(): void
    {
        $this->resetErrorBag();
        $this->equipment = $this->event()->equipment->map(fn ($e) => [
            'id' => (string) $e->id, 'item' => $e->item, 'quantity' => (string) $e->quantity, 'source' => $e->source->value,
            'supplier' => (string) $e->supplier, 'cost' => $e->cost !== null ? (string) (0 + $e->cost) : '',
        ])->all() ?: [$this->blankEquipment()];
        $this->dispatch('open-modal', name: 'catering-equipment');
    }

    public function addEquipment(): void
    {
        $this->equipment[] = $this->blankEquipment();
    }

    protected function blankEquipment(): array
    {
        return ['id' => '', 'item' => '', 'quantity' => '1', 'source' => CateringEquipmentSource::Own->value, 'supplier' => '', 'cost' => ''];
    }

    public function saveEquipment(): void
    {
        $this->save(fn () => CateringCrew::saveEquipment($this->event(), $this->equipment), 'catering-equipment', 'Equipment saved.');
    }

    public function toggleReturned(int $id): void
    {
        $piece = CateringEventEquipment::where('catering_event_id', $this->eventId)->findOrFail($id);
        CateringCrew::markReturned($piece, $piece->returned_at === null);
    }

    public function editSchedule(): void
    {
        $this->resetErrorBag();
        $this->schedule = array_map(fn (array $s) => ['time' => $s['time'], 'what' => $s['what']], $this->event()->schedule ?? []) ?: [['time' => '', 'what' => '']];
        $this->dispatch('open-modal', name: 'catering-schedule');
    }

    public function addStep(): void
    {
        $this->schedule[] = ['time' => '', 'what' => ''];
    }

    public function saveSchedule(): void
    {
        $this->save(fn () => CateringCrew::saveSchedule($this->event(), $this->schedule), 'catering-schedule', 'Timings saved.');
    }

    public function removeRow(string $list, int $index): void
    {
        if (in_array($list, ['staff', 'equipment', 'schedule'], true)) {
            unset($this->{$list}[$index]);
            $this->{$list} = array_values($this->{$list});
        }
    }

    protected function save(\Closure $action, string $modal, string $done): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: $modal);
        $this->toastSuccess($done);
    }

    public function with(): array
    {
        $event = $this->event();

        return [
            'event' => $event,
            'editable' => $event->status !== CateringStatus::Cancelled,
            'costs' => CateringCrew::costs($event),
            'employees' => Employee::query()->where('is_active', true)->orderBy('name')->limit(300)->get(['id', 'name']),
        ];
    }
}; ?>

<div class="mt-6 grid gap-4 lg:grid-cols-3" data-catering-crew>
    <x-ui.card data-crew-staff>
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-bold text-ink">Staff</h2>
            @if ($editable)<x-ui.button size="sm" variant="ghost" wire:click="editStaff" data-edit-staff>Edit</x-ui.button>@endif
        </div>
        @forelse ($event->staff as $person)
            <div class="mt-2 flex justify-between gap-2 text-sm" wire:key="crew-staff-{{ $person->id }}">
                <span class="min-w-0"><span class="font-semibold text-ink">{{ $person->name }}</span>
                    <span class="block text-xs text-ink-faint">{{ $person->role }}{{ $person->arrive_at ? ' · arrives '.$person->arrive_at : '' }}</span></span>
                @if ($person->cost !== null)<span class="shrink-0 text-ink-muted">Rs {{ number_format((float) $person->cost, 0) }}</span>@endif
            </div>
        @empty
            <p class="mt-1 text-sm text-ink-faint">No one assigned yet.</p>
        @endforelse
    </x-ui.card>

    <x-ui.card data-crew-equipment>
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-bold text-ink">Equipment</h2>
            @if ($editable)<x-ui.button size="sm" variant="ghost" wire:click="editEquipment" data-edit-equipment>Edit</x-ui.button>@endif
        </div>
        @forelse ($event->equipment as $piece)
            <label class="mt-2 flex items-start gap-2 text-sm" wire:key="crew-eq-{{ $piece->id }}">
                <input type="checkbox" class="mt-0.5 rounded border-line-strong text-primary focus:ring-link" @checked($piece->returned_at)
                    wire:click="toggleReturned({{ $piece->id }})" data-returned="{{ $piece->id }}" aria-label="Back">
                <span class="min-w-0 flex-1"><span class="text-ink">{{ $piece->quantity }} × {{ $piece->item }}</span>
                    <span
                        class="block text-xs text-ink-faint">{{ $piece->source === CateringEquipmentSource::Rented
                            ? 'Rented'.($piece->supplier ? ' from '.$piece->supplier : '') : 'Our own' }}{{ $piece->returned_at ? ' · back' : '' }}</span></span>
                @if ($piece->cost !== null)<span class="shrink-0 text-ink-muted">Rs {{ number_format((float) $piece->cost, 0) }}</span>@endif
            </label>
        @empty
            <p class="mt-1 text-sm text-ink-faint">Nothing listed yet.</p>
        @endforelse
        @if ($event->equipment->isNotEmpty())<p class="mt-2 text-xs text-ink-faint">Tick each item once it is back.</p>@endif
    </x-ui.card>

    <x-ui.card data-crew-schedule>
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-bold text-ink">Timings</h2>
            @if ($editable)<x-ui.button size="sm" variant="ghost" wire:click="editSchedule" data-edit-schedule>Edit</x-ui.button>@endif
        </div>
        @forelse ($event->schedule ?? [] as $i => $step)
            <p class="mt-2 text-sm" wire:key="crew-step-{{ $i }}"><span class="font-semibold text-ink">{{ $step['time'] }}</span> <span class="text-ink-muted">{{ $step['what'] }}</span></p>
        @empty
            <p class="mt-1 text-sm text-ink-faint">No timings yet: loading, arrival, serving.</p>
        @endforelse
    </x-ui.card>

    @if ($costs['staff'] > 0 || $costs['equipment'] > 0)
        <p class="text-xs text-ink-faint lg:col-span-3" data-crew-costs>
            Staff Rs {{ number_format($costs['staff'], 0) }} · equipment Rs {{ number_format($costs['equipment'], 0) }}{{ $costs['rented'] > 0
                ? ' (rented Rs '.number_format($costs['rented'], 0).')' : '' }}.
            For your planning only: pay staff through Payroll and record rentals under Expenses.
        </p>
    @endif

    @include('livewire.catering.partials.crew-modals')
</div>
