<?php

use App\Actions\Pickups;
use App\Enums\ConsignmentStatus;
use App\Enums\PickupStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\Pickup;
use App\Models\ShipperAccount;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Pickups (Courier group C2): shippers to collect from, by day, and which rider goes. */
new #[Layout('layouts.app')] #[Title('Pickups')] class extends Component
{
    use Toasts, WithPagination;

    public string $show = 'due';
    public ?int $pickupId = null;
    /** @var array<string, string> */
    public array $form = [];
    public string $count = '';
    /** @var list<string> */
    public array $collected = [];

    public function mount(): void
    {
        $this->form = $this->blank();
    }

    protected function blank(): array
    {
        return ['customer_id' => '', 'courier_rider_id' => '', 'pickup_date' => BatchExpiry::today(), 'time_window' => '', 'address' => '', 'phone' => '', 'expected_parcels' => '', 'note' => ''];
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    /** Their usual pickup address and phone, unless something else is typed already. */
    public function updatedFormCustomerId(string $value): void
    {
        $customer = $value === '' ? null : Customer::find((int) $value);

        if ($customer !== null) {
            $this->form['address'] = (string) ShipperAccount::of($customer)->pickup_address;
            $this->form['phone'] = (string) $customer->phone;
        }
    }

    public function edit(?int $id = null): void
    {
        $pickup = $id ? Pickup::findOrFail($id) : null;
        $this->pickupId = $pickup?->id;
        $this->form = $pickup === null ? $this->blank() : [
            'customer_id' => (string) $pickup->customer_id, 'courier_rider_id' => (string) $pickup->courier_rider_id, 'pickup_date' => $pickup->pickup_date->toDateString(), 'time_window' => (string) $pickup->time_window,
            'address' => $pickup->address, 'phone' => (string) $pickup->phone, 'expected_parcels' => (string) $pickup->expected_parcels, 'note' => (string) $pickup->note,
        ];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'pickup-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();

        try {
            Pickups::save(Auth::user()->shop, $this->form, Auth::id(), $this->pickupId ? Pickup::findOrFail($this->pickupId) : null);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }

            return;
        }

        $this->dispatch('close-modal', name: 'pickup-form');
        $this->toastSuccess('Pickup saved.');
    }

    public function openCollect(int $id): void
    {
        $pickup = Pickup::findOrFail($id);
        $this->pickupId = $pickup->id;
        $this->collected = Pickups::ready($pickup)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->count = $this->collected === [] ? '' : (string) count($this->collected);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'pickup-collect');
    }

    public function collect(): void
    {
        $this->resetErrorBag();

        try {
            Pickups::collect(Pickup::findOrFail($this->pickupId), $this->count, $this->collected, Auth::id());
        } catch (ValidationException $e) {
            $this->addError('count', collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'pickup-collect');
        $this->toastSuccess('Collected.');
    }

    public function cancel(int $id): void
    {
        try {
            Pickups::cancel(Pickup::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $today = BatchExpiry::today();
        $pickup = $this->pickupId ? Pickup::find($this->pickupId) : null;

        return [
            'pickups' => Pickup::query()->with(['customer', 'rider.employee'])
                ->when($this->show === 'due', fn ($q) => $q->where('status', PickupStatus::Scheduled->value)->where('pickup_date', '<=', $today)->orderBy('pickup_date'))
                ->when($this->show === 'later', fn ($q) => $q->where('status', PickupStatus::Scheduled->value)->where('pickup_date', '>', $today)->orderBy('pickup_date'))
                ->when($this->show === 'past', fn ($q) => $q->where('status', '!=', PickupStatus::Scheduled->value)->orderByDesc('pickup_date'))
                ->orderBy('id')->paginate(50),
            'shippers' => Customer::query()->orderBy('name')->get(['id', 'name', 'business_name', 'phone']),
            'riders' => CourierRider::query()->where('is_active', true)->with('employee')->get()->sortBy(fn ($rider) => mb_strtolower($rider->name())),
            'booked' => $pickup ? Pickups::ready($pickup)->get() : collect(),
            'today' => $today,
        ];
    }
}; ?>

@php($selectClass = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Shippers to collect from, and who goes">Pickups</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3" data-page-actions>
        <select wire:model.live="show" aria-label="Show" class="rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            <option value="due">Today and overdue</option><option value="later">Coming up</option><option value="past">Collected and cancelled</option>
        </select>
        <div class="flex flex-wrap gap-2">
            <livewire:pickups.reverse />
            <x-ui.button wire:click="edit" data-add-pickup>Add Pickup</x-ui.button>
        </div>
    </div>

    @if ($pickups->isEmpty())
        <x-ui.empty-state title="No pickups here" description="Add one when a shipper asks you to collect. The rider sees it on their phone." />
    @else
        <x-ui.table :headers="['Shipper', 'When', 'Rider', 'Parcels', '']" data-pickups>
            @foreach ($pickups as $pickup)
                <tr wire:key="pickup-{{ $pickup->id }}">
                    <td class="px-4 py-3 text-sm"><span class="font-semibold text-ink">{{ $pickup->customer?->business_name ?: $pickup->customer?->name }}</span><span
                        class="block text-xs text-ink-faint">{{ $pickup->address }}{{ $pickup->phone ? ' · '.$pickup->phone : '' }}</span>@if ($pickup->note)<span
                        class="block text-xs text-ink-muted">{{ $pickup->note }}</span>@endif
                        @if ($pickup->consignment_id)<x-ui.badge variant="info" class="mt-1">Reverse</x-ui.badge>@endif</td>
                    <td class="px-4 py-3 text-sm text-ink">{{ $pickup->pickup_date->toDateString() === $today ? 'Today' : $pickup->pickup_date->format('d M Y') }}@if ($pickup->status === PickupStatus::Scheduled && $pickup->pickup_date->toDateString() < $today) <x-ui.badge variant="warning">Overdue</x-ui.badge>@endif<span class="block text-xs text-ink-faint">{{ $pickup->time_window }}</span></td>
                    <td class="px-4 py-3 text-sm text-ink-muted">{{ $pickup->rider?->name() ?? 'Nobody yet' }}</td>
                    <td class="px-4 py-3 text-sm tabular-nums text-ink">@if ($pickup->status === PickupStatus::Scheduled){{ $pickup->expected_parcels ? 'About '.$pickup->expected_parcels : '—' }}@else<x-ui.badge :variant="$pickup->status->badge()">{{ $pickup->status->label() }}</x-ui.badge>{{ $pickup->collected_parcels ? ' '.$pickup->collected_parcels : '' }}@endif</td>
                    <td class="px-4 py-3 text-right text-sm">
                        @if ($pickup->status === PickupStatus::Scheduled)
                            <x-ui.button size="sm" variant="ghost" wire:click="openCollect({{ $pickup->id }})">Collected</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="edit({{ $pickup->id }})">Edit</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="cancel({{ $pickup->id }})" confirm="Cancel this pickup?" confirm-label="Cancel Pickup">Cancel</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $pickups->links() }}</div>
    @endif

    <x-ui.modal name="pickup-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $pickupId ? 'Edit pickup' : 'Add pickup' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Shipper" name="form.customer_id" for="pickupShipper">
                    <select wire:model.live="form.customer_id" id="pickupShipper" class="{{ $selectClass }}"><option value="">Choose…</option>@foreach ($shippers as $option)<option value="{{ $option->id }}">{{ $option->business_name ?: $option->name }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>@endforeach</select>
                </x-ui.field>
                <x-ui.field label="Rider" name="form.courier_rider_id" for="pickupRider">
                    <select wire:model="form.courier_rider_id" id="pickupRider" class="{{ $selectClass }}"><option value="">Decide later</option>@foreach ($riders as $rider)<option value="{{ $rider->id }}">{{ $rider->name() }}</option>@endforeach</select>
                </x-ui.field>
                <x-ui.field label="Day" name="form.pickup_date" for="pickupDate"><x-ui.input wire:model="form.pickup_date" id="pickupDate" type="date" /></x-ui.field>
                <x-ui.field label="Time" name="form.time_window" for="pickupTime" help="Optional, like 2 to 5 pm"><x-ui.input wire:model="form.time_window" id="pickupTime" /></x-ui.field>
                <x-ui.field label="Address" name="form.address" for="pickupAddress"><x-ui.input wire:model="form.address" id="pickupAddress" /></x-ui.field>
                <x-ui.field label="Phone" name="form.phone" for="pickupPhone"><x-ui.input wire:model="form.phone" id="pickupPhone" type="tel" /></x-ui.field>
                <x-ui.field label="Parcels expected" name="form.expected_parcels" for="pickupExpected" help="Optional"><x-ui.input wire:model="form.expected_parcels" id="pickupExpected" type="number" min="1" /></x-ui.field>
                <x-ui.field label="Note" name="form.note" for="pickupNote" help="Optional"><x-ui.input wire:model="form.note" id="pickupNote" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'pickup-form' })">Back</x-ui.button><x-ui.button type="submit">Save Pickup</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="pickup-collect" max-width="md">
        <form wire:submit="collect" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Collected</h2>
            @if ($booked->isNotEmpty())
                <fieldset class="max-h-60 space-y-2 overflow-y-auto"><legend class="text-sm font-semibold text-ink">Booked by them. Untick any you didn't get.</legend>
                    @foreach ($booked as $parcel)<label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="collected" value="{{ $parcel->id }}" class="rounded border-line-strong text-link focus:ring-link">{{ $parcel->tracking_number }}, {{ $parcel->receiver_name }}</label>@endforeach
                </fieldset>
            @endif
            <x-ui.field label="Parcels collected" name="count" for="pickupCount" help="Include any not booked yet, then book them"><x-ui.input wire:model="count" id="pickupCount" type="number" min="1" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'pickup-collect' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
