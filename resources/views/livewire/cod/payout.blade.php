<?php

use App\Actions\ShipperPayouts;
use App\Livewire\Concerns\Toasts;
use App\Models\ShipperPayout;
use App\Services\ParcelListCsvService;
use App\Services\ShipperPayoutPdfService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One payout to a shipper, with every parcel on it, its statement, and undoing it. */
new #[Layout('layouts.app')] #[Title('Shipper Payout')] class extends Component
{
    use Toasts;

    public ShipperPayout $payout;

    public function print(ShipperPayoutPdfService $pdf)
    {
        return $pdf->download($this->payout);
    }

    public function csv(ParcelListCsvService $files)
    {
        return $files->payout($this->payout);
    }

    public function cancel(): void
    {
        try {
            ShipperPayouts::cancel($this->payout, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->payout->refresh();
        $this->toastSuccess('Payout cancelled. Its parcels are waiting to be paid again.');
    }

    public function with(): array
    {
        return ['count' => $this->payout->items()->count(), 'items' => $this->payout->items()->with('consignment')->limit(ParcelListCsvService::PDF_ROWS)->get(), 'shipper' => $this->payout->customer, 'sale' => $this->payout->sale];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('cod.index', ['tab' => 'payouts']) }}" back-label="COD Cash" :subtitle="($shipper->business_name ?: $shipper->name).' · '.$payout->payout_date->format('d M Y')">{{ $payout->number() }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2" data-page-actions>
        @if ($payout->isCancelled())<x-ui.badge variant="danger">Cancelled</x-ui.badge>@endif
        <span class="grow"></span>
        <x-ui.button variant="secondary" wire:click="csv">Download CSV</x-ui.button>
        <x-ui.button variant="secondary" wire:click="print">Print Statement</x-ui.button>
        @unless ($payout->isCancelled())<x-ui.button variant="ghost" wire:click="cancel" confirm="Cancel this payout? Do it only if the money didn't go, or came back. Its parcels wait to be paid again." confirm-label="Cancel Payout">Cancel Payout</x-ui.button>@endunless
    </div>

    <div class="grid items-start gap-4 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <x-ui.table :headers="['Parcel', 'COD', ...((float) $payout->tax_withheld > 0 ? ['Tax withheld'] : []), 'Charge']" data-payout-items>
                @foreach ($items as $item)
                    <tr wire:key="item-{{ $item->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $item->consignment) }}" wire:navigate class="font-semibold text-link">{{ $item->consignment->tracking_number }}</a><span class="block text-xs text-ink-faint">{{ $item->consignment->receiver_name }} · {{ $item->consignment->status->label() }}</span></td>
                        <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink">{{ (float) $item->cod_amount > 0 ? number_format((float) $item->cod_amount, 2) : '—' }}</td>
                        @if ((float) $payout->tax_withheld > 0)<td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink-muted">{{ (float) $item->tax_withheld > 0 ? number_format((float) $item->tax_withheld, 2) : '—' }}</td>@endif
                        <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink-muted">{{ (float) $item->charge > 0 ? number_format((float) $item->charge, 2) : '—' }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
            @if ($count > $items->count())<p class="mt-2 text-sm text-ink-muted">The first {{ number_format($items->count()) }} of {{ number_format($count) }}. Download the CSV for all of them.</p>@endif
        </div>
        <x-ui.card title="Payout">
            <dl class="space-y-1.5 text-sm" data-payout-sums>
                <div class="flex justify-between gap-3"><dt class="text-ink-muted">COD collected</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $payout->cod_total, 2) }}</dd></div>
                @if ((float) $payout->tax_withheld > 0)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Tax withheld, {{ $payout->taxRateLabel() }} of the COD</dt><dd class="tabular-nums text-ink">− Rs {{ number_format((float) $payout->tax_withheld, 2) }}</dd></div>@endif
                @if ((float) $payout->charges > 0)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Your charges</dt><dd class="tabular-nums text-ink">− Rs {{ number_format((float) $payout->charges, 2) }}</dd></div>@endif
                @if ((float) $payout->sales_tax > 0)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Sales tax on your charges</dt><dd class="tabular-nums text-ink">− Rs {{ number_format((float) $payout->sales_tax, 2) }}</dd></div>@endif
                <div class="flex justify-between gap-3 border-t border-line pt-1.5 text-base font-bold"><dt class="text-ink">Paid</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $payout->net_amount, 2) }}</dd></div>
            </dl>
            <p class="mt-3 text-sm text-ink-muted">{{ (float) $payout->net_amount > 0 ? 'From '.($payout->shopAccount?->name ?? 'cash in hand') : 'No money moved' }}{{ $payout->reference ? ' · '.$payout->reference : '' }}</p>
            @if ($payout->note)<p class="mt-1 text-sm text-ink-muted">{{ $payout->note }}</p>@endif
            @if ($sale)<p class="mt-3 text-sm"><a href="{{ route('sales.show', $sale) }}" wire:navigate class="font-semibold text-link">Open the bill for your charges</a></p>@endif
        </x-ui.card>
    </div>
</div>
