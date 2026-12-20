<?php

use App\Enums\ShopTerm;
use App\Models\ImportShipment;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * An importer's shipments (Company group P2, App\Actions\ImportShipments):
 * where each one is, from its LC to clearance, with what landing it cost.
 * A shipment is added from its purchase order.
 */
new #[Layout('layouts.app')] #[Title('Import Shipments')] class extends Component
{
    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    public function with(): array
    {
        $shipments = ImportShipment::query()->with('purchaseOrder.vendor')
            ->whereNull('cancelled_at')
            ->when($this->show === 'open', fn ($q) => $q->whereNull('cleared_on'), fn ($q) => $q->whereNotNull('cleared_on'))
            ->orderByDesc('number')->limit(200)->get();

        return [
            'shipments' => $shipments,
            'charges' => DB::table('landed_charges')->whereIn('import_shipment_id', $shipments->pluck('id'))->where('status', '!=', 'cancelled')->groupBy('import_shipment_id')->pluck(DB::raw('SUM(amount)'), 'import_shipment_id'),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Imports on their way, and what landing them cost">Import Shipments</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'On the way', 'cleared' => 'Cleared']" label="Show" class="max-w-md" />
        <x-ui.button href="{{ route('purchase-orders.index') }}" wire:navigate variant="secondary">Purchase Orders</x-ui.button>
    </div>

    @if ($shipments->isEmpty())
        <x-ui.empty-state title="No shipments here" description="Add a shipment from its purchase order to track its LC, bill of lading and arrival, receive goods against it and spread its duty and clearing into their cost." />
    @else
        <x-ui.table :headers="['Shipment', 'Order', 'Where it is', 'LC', 'Bill of lading', 'Expected', 'Import charges', '']" data-import-shipments>
            @foreach ($shipments as $shipment)
                <tr wire:key="import-shipment-{{ $shipment->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $shipment->reference() }}@if ($shipment->reference)<span class="block text-xs font-normal text-ink-faint">{{ $shipment->reference }}</span>@endif</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $shipment->purchaseOrder?->number() }}<span class="block text-xs text-ink-faint">{{ $shipment->purchaseOrder?->vendor?->name }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $shipment->stage() }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $shipment->lc_number ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $shipment->bl_number ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ ($shipment->arrived_on ?? $shipment->expected_on)?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">Rs {{ number_format((float) ($charges[$shipment->id] ?? 0), 2) }}</td>
                    <td class="px-4 py-2.5 text-right text-sm"><a href="{{ route('import-shipments.show', $shipment) }}" wire:navigate class="text-xs font-semibold text-link">Open</a></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</div>
