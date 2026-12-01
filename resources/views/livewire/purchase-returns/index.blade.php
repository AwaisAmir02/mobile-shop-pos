<?php

use App\Actions\PurchaseReturns;
use App\Livewire\Concerns\ExportsReportTable;
use App\Livewire\Concerns\GuardsExportSize;
use App\Livewire\Concerns\Toasts;
use App\Models\PurchaseReturn;
use App\Models\Vendor;
use App\ReportQueries\PurchaseReturnReport;
use App\Services\DebitNotePdfService;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Goods sent back to vendors (W10, and every retail shop), each with its debit note; filtered, totalled and exported (PurchaseReturnReport). */
new #[Layout('layouts.app')] #[Title('Purchase Returns')] class extends Component
{
    use ExportsReportTable, GuardsExportSize, Toasts, WithPagination;

    public string $from = '';
    public string $to = '';
    public string $vendorId = '';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['from', 'to', 'vendorId'], true)) {
            $this->resetPage();
        }
    }

    protected function report(): PurchaseReturnReport
    {
        return new PurchaseReturnReport($this->from, $this->to, $this->vendorId);
    }

    protected function reportTitle(): string
    {
        return 'Purchase Returns';
    }

    public function cancel(int $id): void
    {
        PurchaseReturns::cancel(PurchaseReturn::findOrFail($id), Auth::id());
        $this->toastSuccess('Return cancelled. The goods are back in stock and owed for again.');
    }

    public function debitNote(int $id): StreamedResponse
    {
        return app(DebitNotePdfService::class)->download(PurchaseReturn::findOrFail($id));
    }

    public function with(): array
    {
        $report = $this->report();

        return [
            'returns' => $report->query()->with(['vendor', 'items'])->latest('return_date')->latest('id')->paginate(15),
            'totals' => $report->totals(),
            'vendors' => Vendor::query()->whereIn('id', PurchaseReturn::query()->select('vendor_id'))->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Expired, damaged or wrong stock sent back to the vendor, with a debit note for each">Purchase Returns</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="stock" />

    <div class="mb-4 flex justify-end">
        <x-ui.button href="{{ route('purchase-returns.create') }}" wire:navigate data-new-return>Return to Vendor</x-ui.button>
    </div>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to) + (int) filled($vendorId)">
        <x-ui.date-range />

        <x-ui.field label="Vendor" name="vendorId" for="vendorId" class="w-full sm:w-48">
            <x-ui.select wire:model.live="vendorId" id="vendorId">
                <option value="">All vendors</option>
                @foreach ($vendors as $vendor)
                    <option value="{{ $vendor->id }}">{{ $vendor->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>

        <x-slot:actions>
            <x-ui.export-dropdown />
        </x-slot:actions>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Returned to Vendors" :value="'Rs '.number_format($totals['value'], 2)" :sub="$totals['count'].' debit '.\Illuminate\Support\Str::plural('note', $totals['count']).', '.$totals['vendors'].' '.\Illuminate\Support\Str::plural('vendor', $totals['vendors'])" tone="brand" />
    </x-ui.stat-row>

    @if ($returns->isEmpty())
        <x-ui.empty-state title="No returns yet" description="When stock goes back to a vendor, record it here: it leaves stock and comes off what you owe them." />
    @else
        <x-ui.table stack :headers="['Debit note', 'Vendor', 'Date', 'Items', 'Value', '']">
            @foreach ($returns as $return)
                <x-ui.table-row wire:key="return-{{ $return->id }}" data-return="{{ $return->id }}" @class(['opacity-60' => $return->isCancelled()])>
                    <x-ui.table-cell primary>
                        <span class="font-semibold text-ink">{{ $return->number() }}</span>
                        <span class="block text-xs text-ink-faint">{{ $return->reasonLabel() }}{{ $return->isCancelled() ? ' · cancelled' : '' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Vendor">{{ $return->vendor?->name }}</x-ui.table-cell>
                    <x-ui.table-cell label="Date">{{ $return->return_date->format('d M Y') }}</x-ui.table-cell>
                    <x-ui.table-cell label="Items" class="max-w-[16rem] truncate">{{ $return->items->map(fn ($i) => $i->product_name.' × '.\App\Support\Quantity::grouped($i->quantity))->implode(', ') }}</x-ui.table-cell>
                    <x-ui.table-cell label="Value" class="font-semibold tabular-nums text-ink">Rs {{ number_format($return->total_value, 2) }}</x-ui.table-cell>
                    <x-ui.table-cell actions align="right">
                        <x-ui.row-actions label="Actions for {{ $return->number() }}">
                            <x-ui.menu-item wire:click="debitNote({{ $return->id }})">Debit note PDF</x-ui.menu-item>
                            @unless ($return->isCancelled())
                                <x-ui.menu-divider />
                                <x-ui.menu-item danger wire:click="cancel({{ $return->id }})" confirm="Cancel {{ $return->number() }}? The goods go back into stock and the vendor is owed for them again." confirm-label="Cancel return">Cancel</x-ui.menu-item>
                            @endunless
                        </x-ui.row-actions>
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>

        <div class="mt-4">{{ $returns->links() }}</div>
    @endif
</div>
