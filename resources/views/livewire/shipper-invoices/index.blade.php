<?php

use App\Actions\ShipperInvoices;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Support\BatchExpiry;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Shipper Invoices (Courier group C4): charges not billed yet, and the invoices made from them. */
new #[Layout('layouts.app')] #[Title('Shipper Invoices')] class extends Component
{
    use Toasts, WithPagination;

    public string $upTo = '';

    /** Up to the end of last month: what a monthly bill is for. */
    public function mount(): void
    {
        $this->upTo = Carbon::parse(BatchExpiry::today())->startOfMonth()->subDay()->toDateString();
    }

    public function create(int $customerId): void
    {
        $this->attempt(function () use ($customerId) {
            $sale = ShipperInvoices::create(Customer::findOrFail($customerId), $this->upTo, Auth::id());
            $this->toastSuccess('Invoice '.$sale->invoiceNumber().' made.');
        });
    }

    public function createAll(): void
    {
        $this->attempt(function () {
            $made = ShipperInvoices::createAll(Auth::user()->shop_id, $this->upTo, Auth::id());
            $this->toastSuccess($made === 1 ? '1 invoice made.' : $made.' invoices made.');
        });
    }

    protected function attempt(\Closure $action): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->addError('upTo', collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;
        $upTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->upTo) ? $this->upTo : BatchExpiry::today();
        $unbilled = ShipperInvoices::unbilled($shopId, $upTo)->selectRaw('customer_id, COUNT(*) as parcels, SUM(charged_amount) as charges')->groupBy('customer_id')->orderByDesc('charges')->toBase()->get();
        $monthly = ShipperInvoices::monthlyIds($shopId)->all();

        return [
            'unbilled' => $unbilled,
            'customers' => Customer::query()->whereIn('id', $unbilled->pluck('customer_id'))->get()->keyBy('id'),
            'monthly' => $monthly,
            'monthlyWaiting' => $unbilled->whereIn('customer_id', $monthly)->count(),
            'invoices' => ShipperInvoices::made($shopId)->with(['customer', 'payments'])->latest('id')->paginate(30),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Bill shippers who pay by the month">Shipper Invoices</x-ui.page-header>
    </x-slot>

    <x-ui.card title="Not billed yet" class="mb-6" data-unbilled>
        <div class="mb-4 flex flex-wrap items-end gap-3">
            <x-ui.field label="Parcels finished up to" name="upTo" for="upTo"><x-ui.input wire:model.live="upTo" id="upTo" type="date" /></x-ui.field>
            @if ($monthlyWaiting > 1)<x-ui.button wire:click="createAll" confirm="Make {{ $monthlyWaiting }} invoices, one for each monthly shipper?" confirm-label="Make Invoices">Invoice All Monthly Shippers</x-ui.button>@endif
        </div>
        @if ($unbilled->isEmpty())
            <p class="text-sm text-ink-muted">Nothing to bill up to this date. Set a shipper to “Billed monthly” on their page under Shippers.</p>
        @else
            <x-ui.table :headers="['Shipper', 'Parcels', 'Charges', '']">
                @foreach ($unbilled as $row)
                    @php($shipper = $customers[$row->customer_id])
                    <tr wire:key="unbilled-{{ $row->customer_id }}">
                        <td class="px-4 py-3 text-sm"><a href="{{ route('customers.show', $shipper) }}" wire:navigate class="font-semibold text-link">{{ $shipper->business_name ?: $shipper->name }}</a><span class="block text-xs text-ink-faint">{{ in_array($shipper->id, $monthly, true) ? 'Billed monthly' : 'Charges with no COD to come off: also taken on their next payout' }}</span></td>
                        <td class="px-4 py-3 text-sm tabular-nums text-ink">{{ number_format((int) $row->parcels) }}</td>
                        <td class="px-4 py-3 text-sm font-semibold tabular-nums text-ink">Rs {{ number_format((float) $row->charges, 2) }}</td>
                        <td class="px-4 py-3 text-right text-sm"><x-ui.button size="sm" variant="secondary" wire:click="create({{ $row->customer_id }})" wire:loading.attr="disabled">Make Invoice</x-ui.button></td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="mt-3 text-xs text-ink-faint">Before sales tax, which is added if you charge it.</p>
        @endif
    </x-ui.card>

    @if ($invoices->isEmpty())
        <x-ui.empty-state title="No invoices yet" description="Each invoice you make is listed here with what is still to pay, and counts in what the shipper owes you." />
    @else
        <x-ui.table :headers="['Invoice', 'Shipper', 'Total', 'Still to pay', '']" data-shipper-invoices>
            @foreach ($invoices as $sale)
                @php($due = $sale->amountDue())
                <tr wire:key="invoice-{{ $sale->id }}">
                    <td class="px-4 py-3 text-sm"><a href="{{ route('sales.show', $sale) }}" wire:navigate class="font-semibold text-link">{{ $sale->invoiceNumber() }}</a><span class="block text-xs text-ink-faint">{{ $sale->created_at->format('d M Y') }}</span></td>
                    <td class="px-4 py-3 text-sm text-ink">{{ $sale->customer?->business_name ?: $sale->customer?->name }}</td>
                    <td class="px-4 py-3 text-sm tabular-nums text-ink">Rs {{ number_format((float) $sale->total, 2) }}</td>
                    <td class="px-4 py-3 text-sm tabular-nums">@if ($due > 0)<span class="font-semibold text-ink">Rs {{ number_format($due, 2) }}</span>@else<x-ui.badge variant="success">Paid</x-ui.badge>@endif</td>
                    <td class="px-4 py-3 text-right text-sm"><a href="{{ route('shipper-invoices.statement', $sale) }}" class="font-semibold text-link">Parcel List</a><a href="{{ route('shipper-invoices.statement', [$sale, 'as' => 'csv']) }}" class="ml-3 font-semibold text-link">CSV</a></td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $invoices->links() }}</div>
    @endif
</div>
