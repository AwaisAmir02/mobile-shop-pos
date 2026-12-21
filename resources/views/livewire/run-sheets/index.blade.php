<?php

use App\Actions\Consignments;
use App\Actions\RunSheets;
use App\Enums\CityDelivery;
use App\Enums\ConsignmentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\CourierRider;
use App\Models\RunSheet;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Run Sheets (Courier group C2): scan or tick parcels, hand them to a rider, and the sheets out now. */
new #[Layout('layouts.app')] #[Title('Run Sheets')] class extends Component
{
    use Toasts, WithPagination;

    public string $riderId = '';
    public string $scan = '';
    public string $city = '';
    /** @var list<string> parcels to hand over, scanned or ticked */
    public array $picked = [];

    public function updatedCity(): void
    {
        $this->resetPage('ready');
    }

    public function addScanned(): void
    {
        $number = trim($this->scan);
        $this->scan = '';

        if ($number === '') {
            return;
        }

        $parcel = Consignments::find(Auth::user()->shop_id, $number);
        $problem = $parcel === null ? 'No parcel has the number '.$number.'.' : RunSheets::problem($parcel, CourierNetwork::usedBy(Auth::user()->shop) ? BranchContext::current()->recordingBranchIdFor($parcel->shop_id) : null);

        if ($problem !== null) {
            $this->toastError($problem);

            return;
        }

        if (! in_array((string) $parcel->id, $this->picked, true)) {
            $this->picked[] = (string) $parcel->id;
        }
    }

    public function clearPicked(): void
    {
        $this->picked = [];
    }

    public function handOver(): void
    {
        $this->resetErrorBag();
        $rider = $this->riderId === '' ? null : CourierRider::query()->findOrFail((int) $this->riderId);

        if ($rider === null) {
            $this->addError('riderId', 'Choose the rider.');

            return;
        }

        try {
            $sheet = RunSheets::dispatch($rider, $this->picked, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess(count($this->picked).' '.(count($this->picked) === 1 ? 'parcel' : 'parcels').' given to '.$rider->name().'.');
        $this->picked = [];
        $this->redirectRoute('run-sheets.show', $sheet, navigate: true);
    }

    public function with(): array
    {
        $ready = Consignment::query()->whereNull('run_sheet_id')->whereIn('status', [ConsignmentStatus::Booked->value, ConsignmentStatus::PickedUp->value, ConsignmentStatus::AtOffice->value, ConsignmentStatus::Attempted->value, ConsignmentStatus::Returning->value])
            // A network's branch gives out what is there and has nowhere further to go.
            ->when(CourierNetwork::usedBy(Auth::user()->shop), fn ($q) => $q->heldAt($here = BranchContext::current()->recordingBranchIdFor(Auth::user()->shop_id))->whereNull('courier_bag_id')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', ConsignmentStatus::Returning->value)->where('branch_id', $here))
                ->orWhere(fn ($q) => $q->where('status', '!=', ConsignmentStatus::Returning->value)->whereRaw('COALESCE(destination_branch_id, branch_id) = ?', [$here]))))
            ->when($this->city !== '', fn ($q) => $q->where('courier_city_id', (int) $this->city))->orderBy('city_name')->orderBy('id');

        return [
            'riders' => CourierRider::query()->where('is_active', true)->with('employee')->get()->sortBy(fn ($rider) => mb_strtolower($rider->name())),
            'ready' => $ready->paginate(50, pageName: 'ready'),
            'readyCod' => round((float) Consignment::query()->whereIn('id', $this->picked)->where('status', '!=', ConsignmentStatus::Returning->value)->sum('cod_amount'), 2),
            'cities' => CourierCity::query()->orderBy('name')->get(['id', 'name', 'delivery']),
            'partnerCities' => CourierCity::query()->where('delivery', CityDelivery::Partner->value)->pluck('id')->flip(),
            'sheets' => RunSheet::query()->with(['rider.employee'])->withCount(['items', 'items as open_count' => fn ($q) => $q->whereNull('outcome')])->orderByRaw("status = 'out' desc")->latest('id')->paginate(20, pageName: 'sheets'),
        ];
    }
}; ?>

@php($selectClass = 'rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Give parcels to a rider, and see who is out">Run Sheets</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex justify-end" data-page-actions><x-ui.button variant="secondary" :href="route('courier-riders.index')">Riders</x-ui.button></div>

    <x-ui.card title="Give parcels to a rider">
        <div class="flex flex-wrap items-end gap-3">
            <form wire:submit="addScanned" class="flex items-end gap-2" data-run-scan>
                <div class="w-56"><x-ui.input wire:model="scan" aria-label="Scan a parcel" placeholder="Scan a parcel" autocomplete="off" /></div>
                <x-ui.button type="submit" variant="secondary">Add</x-ui.button>
            </form>
            <select wire:model.live="city" aria-label="City" class="max-w-48 {{ $selectClass }}">
                <option value="">Every city</option>
                @foreach ($cities as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
            </select>
            <x-ui.field name="riderId" for="runRider">
                <select wire:model="riderId" id="runRider" aria-label="Rider" class="max-w-48 {{ $selectClass }}">
                    <option value="">Choose the rider</option>
                    @foreach ($riders as $rider)<option value="{{ $rider->id }}">{{ $rider->name() }}</option>@endforeach
                </select>
            </x-ui.field>
            <x-ui.button wire:click="handOver" data-hand-over>Hand Over{{ $picked ? ' ('.count($picked).')' : '' }}</x-ui.button>
            @if ($picked)<p class="text-sm text-ink-muted">To collect: <b class="tabular-nums text-ink">Rs {{ number_format($readyCod) }}</b> <button type="button" wire:click="clearPicked" class="ml-2 font-semibold text-link">Clear</button></p>@endif
        </div>
        @if ($riders->isEmpty())<p class="mt-3 text-sm text-ink-muted">You have no riders yet. <a href="{{ route('courier-riders.index') }}" wire:navigate class="font-semibold text-link">Add one</a>, yourself first if you deliver too.</p>@endif

        @if ($ready->isEmpty())
            <x-ui.empty-state class="mt-6" title="Nothing waiting" description="Parcels you book or receive at the office show here until a rider takes them." />
        @else
            <x-ui.table class="mt-4" :headers="['', 'Parcel', 'Receiver', 'Where', 'COD', 'Status']" data-ready-parcels>
                @foreach ($ready as $parcel)
                    <tr wire:key="ready-{{ $parcel->id }}">
                        <td class="px-4 py-2.5"><input type="checkbox" wire:model.live="picked" value="{{ $parcel->id }}" aria-label="Select {{ $parcel->tracking_number }}" class="rounded border-line-strong text-link focus:ring-link"></td>
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $parcel->status === ConsignmentStatus::Returning ? $parcel->sender_name : $parcel->receiver_name }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $parcel->status === ConsignmentStatus::Returning ? 'Back to the shipper' : $parcel->city_name.', '.\Illuminate\Support\Str::limit($parcel->receiver_address, 50) }}@if (isset($partnerCities[$parcel->courier_city_id]) && $parcel->status !== ConsignmentStatus::Returning)<span class="block text-xs text-ink-faint">You marked this city as forwarded</span>@endif</td>
                        <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 && $parcel->status !== ConsignmentStatus::Returning ? 'Rs '.number_format((float) $parcel->cod_amount) : '—' }}</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$parcel->status->badge()">{{ $parcel->status->label() }}</x-ui.badge>@if ($parcel->attempts)<span class="block text-xs text-ink-faint">{{ $parcel->attempts === 1 ? 'Tried once' : 'Tried '.$parcel->attempts.' times' }}</span>@endif</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $ready->links() }}</div>
        @endif
    </x-ui.card>

    @if ($sheets->isNotEmpty())
        <x-ui.card title="Sheets" class="mt-6">
            <x-ui.table :headers="['Sheet', 'Rider', 'Parcels', 'Status']" data-run-sheets>
                @foreach ($sheets as $sheet)
                    <tr wire:key="sheet-{{ $sheet->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('run-sheets.show', $sheet) }}" wire:navigate class="font-semibold text-link">{{ $sheet->number() }}</a><span class="block text-xs text-ink-faint">{{ $sheet->run_date->format('d M Y') }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $sheet->rider->name() }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $sheet->items_count }}@if ($sheet->isOut())<span class="text-ink-faint"> · {{ $sheet->open_count }} to go</span>@endif</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$sheet->status->badge()">{{ $sheet->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $sheets->links() }}</div>
        </x-ui.card>
    @endif
</div>
