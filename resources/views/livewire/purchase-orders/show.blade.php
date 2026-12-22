<?php

use App\Actions\CancelPurchaseOrder;
use App\Actions\ForeignPayments;
use App\Actions\ImportShipments;
use App\Actions\Inspections;
use App\Enums\CompanyTool;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\PurchaseOrder;
use App\Models\Scopes\ExcludesCancelledScope;
use App\Services\PurchaseOrderPdfService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Layout('layouts.app')] #[Title('Purchase Order')] class extends Component
{
    use ChoosesPaymentSource, Toasts;

    public int $orderId;
    public string $cancelReason = '';

    // Paying a foreign order in its currency (Company group P2).
    public string $foreignAmount = '';
    public string $paymentRate = '';

    public function mount(int $order): void
    {
        $this->orderId = $this->order($order)->id;
    }

    protected function order(?int $id = null): PurchaseOrder
    {
        return PurchaseOrder::withoutGlobalScope(ExcludesCancelledScope::class)
            ->inCurrentBranch()
            ->with(['vendor', 'branch', 'user', 'lines.activeGrnLines', 'lines.product', 'grns.lines', 'grns.user'])
            ->findOrFail($id ?? $this->orderId);
    }

    public function with(): array
    {
        $order = $this->order();
        $enabled = (bool) Auth::user()->shop?->purchase_orders_enabled;
        $canManage = $enabled && Auth::user()->hasAccessTo('purchase-orders');

        return [
            'order' => $order,
            'awaiting' => Inspections::awaitingLines($order->grns->flatMap(fn ($grn) => $grn->lines->modelKeys())),
            'enabled' => $enabled,
            'canEdit' => $canManage && $order->isEditable(),
            'canCancel' => $canManage && ! $order->isCancelled() && $order->grns->isEmpty(),
            'canClose' => $canManage && $order->canReceive() && $order->grns->isNotEmpty(),
            'canReceive' => $enabled && $order->canReceive() && Auth::user()->hasAccessTo('receive-goods'),
            'canSeeReceipts' => Auth::user()->hasAccessTo('receive-goods'),
            'imports' => Auth::user()->shop->usesTool(CompanyTool::Imports),
            'shipments' => $order->importShipments()->withoutGlobalScopes()->whereNull('cancelled_at')->get(),
            'canAddShipment' => $canManage && $order->canReceive() && Auth::user()->shop->usesTool(CompanyTool::Imports),
            'foreignOwed' => $order->currency !== null ? ForeignPayments::owedOnOrder($order) : 0.0,
            'canPay' => $order->currency !== null && Auth::user()->hasAccessTo('stock-ins'),
        ];
    }

    public function addShipment(): void
    {
        abort_unless(Auth::user()->hasAccessTo('purchase-orders') && Auth::user()->shop->usesTool(CompanyTool::Imports), 403);

        $shipment = ImportShipments::create($this->order(), [], Auth::id());
        $this->redirectRoute('import-shipments.show', $shipment->id, navigate: true);
    }

    public function payInCurrency(): void
    {
        abort_unless(Auth::user()->hasAccessTo('stock-ins'), 403);

        $order = $this->order();
        ForeignPayments::payVendor($order, $this->foreignAmount, $this->paymentRate, (string) $this->paidFrom, Auth::id());
        $this->reset(['foreignAmount', 'paymentRate']);
        $this->paidFrom = 'cash';
        $this->toastSuccess('Payment recorded.');
    }

    public function closeShort(): void
    {
        abort_unless(Auth::user()->hasAccessTo('purchase-orders'), 403);

        CancelPurchaseOrder::closeShort($this->order(), Auth::id());
        $this->toastSuccess('Order closed short.');
    }

    public function cancelOrder(): void
    {
        abort_unless(Auth::user()->hasAccessTo('purchase-orders'), 403);

        CancelPurchaseOrder::handle($this->order(), Auth::id(), $this->cancelReason);
        $this->dispatch('close-modal', name: 'cancel-po-form');
        $this->cancelReason = '';
        $this->toastSuccess('Order cancelled.');
    }

    public function downloadPdf(PurchaseOrderPdfService $pdf): StreamedResponse
    {
        return $pdf->download($this->order());
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('purchase-orders.index') }}" back-label="Purchase Orders">{{ $order->number() }}</x-ui.page-header>
    </x-slot>

    @unless ($enabled)
        <div class="mb-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm text-warning">
            Purchase orders aren't on your plan right now, so this order is read-only. Use <a href="{{ route('stock-ins.index') }}" wire:navigate class="font-medium underline">Stock In</a> to receive goods.
        </div>
    @endunless

    <x-ui.error :messages="$errors->get('order')" class="mb-4" />

    <div class="mb-4 flex flex-wrap items-center gap-2">
        <x-ui.badge :variant="$order->status->badge()">{{ $order->status->label() }}</x-ui.badge>
        <div class="grow"></div>
        @if ($canReceive)
            <x-ui.button href="{{ route('purchase-orders.receive', $order->id) }}" wire:navigate size="sm">Receive Goods</x-ui.button>
        @endif
        @if ($canEdit)
            <x-ui.button href="{{ route('purchase-orders.edit', $order->id) }}" wire:navigate size="sm" variant="secondary">Edit</x-ui.button>
        @endif
        <x-ui.button size="sm" variant="secondary" wire:click="downloadPdf">Download PDF</x-ui.button>
        @if ($canClose)
            <x-ui.button size="sm" variant="secondary" wire:click="closeShort" confirm="You won't be able to receive the rest against it. What already arrived stays, along with what you owe for it." confirm-title="Close this order short?" confirm-label="Close Short">Close Short</x-ui.button>
        @endif
        @if ($canCancel)
            <x-ui.button size="sm" variant="danger-outline" x-on:click="$dispatch('open-modal', { name: 'cancel-po-form' })">Cancel Order</x-ui.button>
        @endif
    </div>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Details" class="lg:col-span-1">
            <dl class="space-y-3 text-sm">
                <div><dt class="text-ink-faint">Vendor</dt><dd class="font-medium text-ink">{{ $order->vendor?->name ?? '—' }}</dd></div>
                <div><dt class="text-ink-faint">Ordered</dt><dd class="font-medium text-ink">{{ $order->order_date->format('d M Y') }}</dd></div>
                <div><dt class="text-ink-faint">Expected</dt><dd class="font-medium text-ink">{{ $order->expected_date?->format('d M Y') ?? '—' }}</dd></div>
                <div><dt class="text-ink-faint">Deliver to</dt><dd class="font-medium text-ink">{{ $order->branch?->name ?? '—' }}</dd></div>
                @if ($order->currency)
                    <div><dt class="text-ink-faint">Currency</dt><dd class="font-medium text-ink">{{ $order->currency->label() }}, expected at Rs {{ rtrim(rtrim(number_format((float) $order->exchange_rate, 4), '0'), '.') }}</dd></div>
                    <div><dt class="text-ink-faint">Order value</dt><dd class="font-medium text-ink">{{ $order->currency->format($order->orderedAmount()) }}</dd></div>
                    <div data-foreign-owed><dt class="text-ink-faint">Still owed on what arrived</dt><dd class="font-medium text-ink">{{ $order->currency->format($foreignOwed) }}</dd></div>
                @else
                    <div><dt class="text-ink-faint">Order value</dt><dd class="font-medium text-ink">Rs {{ number_format($order->orderedAmount(), 2) }}</dd></div>
                @endif
                @if ($order->note)
                    <div><dt class="text-ink-faint">Note</dt><dd class="font-medium text-ink">{{ $order->note }}</dd></div>
                @endif
                @if ($order->cancel_reason)
                    <div><dt class="text-ink-faint">Cancelled because</dt><dd class="font-medium text-ink">{{ $order->cancel_reason }}</dd></div>
                @endif
            </dl>
        </x-ui.card>

        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Products" :padding="false">
                <x-ui.table stack :headers="['Product', 'Ordered', 'Received', 'Still to come', 'Expected Cost']">
                    @foreach ($order->lines as $line)
                        <x-ui.table-row wire:key="po-line-{{ $line->id }}">
                            <x-ui.table-cell primary class="font-medium text-ink">
                                {{ $line->product_name }}
                                @if ($line->product_id === null)
                                    <span class="text-xs text-danger">(product deleted)</span>
                                @endif
                            </x-ui.table-cell>
                            <x-ui.table-cell label="Ordered">{{ $line->unit->groupedAmount($line->quantity) }}</x-ui.table-cell>
                            <x-ui.table-cell label="Received">{{ $line->unit->groupedAmount($line->receivedQuantity()) }}</x-ui.table-cell>
                            <x-ui.table-cell label="Still to come">{{ $line->unit->groupedAmount($line->outstandingQuantity()) }}</x-ui.table-cell>
                            <x-ui.table-cell label="Expected Cost">{{ $line->expected_cost === null ? '—' : ($order->currency ? $order->currency->format($line->expected_cost) : 'Rs '.number_format($line->expected_cost, 2)) }}</x-ui.table-cell>
                        </x-ui.table-row>
                    @endforeach
                </x-ui.table>
            </x-ui.card>

            <x-ui.card title="Goods Received" :padding="false">
                @if ($order->grns->isEmpty())
                    <p class="px-5 py-4 text-sm text-ink-faint">Nothing received yet.</p>
                @else
                    <x-ui.table stack :headers="['Receipt', 'Received', 'Products', 'By']">
                        @foreach ($order->grns as $grn)
                            <x-ui.table-row wire:key="po-grn-{{ $grn->id }}">
                                <x-ui.table-cell primary class="font-medium text-ink">{{ $grn->number() }}</x-ui.table-cell>
                                <x-ui.table-cell label="Received">{{ $grn->received_on->format('d M Y') }}</x-ui.table-cell>
                                <x-ui.table-cell label="Products">{{ $grn->lines->map(fn ($line) => $line->product_name.' × '.$line->unit->amount($line->quantity).(in_array($line->id, $awaiting, true) ? ' (awaiting inspection)' : ''))->implode(', ') }}</x-ui.table-cell>
                                <x-ui.table-cell label="By">{{ $grn->user?->name ?? '—' }}</x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                    @if ($canSeeReceipts)
                        <p class="px-5 py-3 text-sm"><a href="{{ route('purchase-orders.receipts', ['po' => $order->id]) }}" wire:navigate class="font-semibold text-link hover:underline">Manage these receipts</a></p>
                    @endif
                @endif
            </x-ui.card>

            @if ($imports)
                <x-ui.card title="Shipments" description="Each shipment's LC, bill of lading and dates, and the duty and clearing that landed it." :padding="false" data-order-shipments>
                    @if ($shipments->isEmpty())
                        <p class="px-5 py-4 text-sm text-ink-faint">No shipments yet. Add one to track it and spread its import charges.</p>
                    @else
                        <x-ui.table stack :headers="['Shipment', 'Where it is', 'LC', 'Bill of lading', 'Expected']">
                            @foreach ($shipments as $shipment)
                                <x-ui.table-row wire:key="po-shipment-{{ $shipment->id }}">
                                    <x-ui.table-cell primary class="font-medium text-ink"><a href="{{ route('import-shipments.show', $shipment->id) }}" wire:navigate class="text-link hover:underline">{{ $shipment->reference() }}</a>{{ $shipment->reference ? ' · '.$shipment->reference : '' }}</x-ui.table-cell>
                                    <x-ui.table-cell label="Where it is">{{ $shipment->stage() }}</x-ui.table-cell>
                                    <x-ui.table-cell label="LC">{{ $shipment->lc_number ?? '—' }}</x-ui.table-cell>
                                    <x-ui.table-cell label="Bill of lading">{{ $shipment->bl_number ?? '—' }}</x-ui.table-cell>
                                    <x-ui.table-cell label="Expected">{{ $shipment->expected_on?->format('d M Y') ?? '—' }}</x-ui.table-cell>
                                </x-ui.table-row>
                            @endforeach
                        </x-ui.table>
                    @endif
                    @if ($canAddShipment)
                        <div class="px-5 py-3"><x-ui.button size="sm" variant="secondary" wire:click="addShipment">Add Shipment</x-ui.button></div>
                    @endif
                </x-ui.card>
            @endif

            @if ($canPay && $foreignOwed > 0)
                <x-ui.card :title="'Pay in '.$order->currency->value" description="Settles that much of what arrived at the rate it was booked at. The rupees over or under at today's rate are kept as an exchange gain or loss." data-pay-in-currency>
                    <form wire:submit="payInCurrency" class="grid grid-cols-1 gap-4 sm:grid-cols-3 sm:items-start">
                        <x-ui.field :label="'Amount ('.$order->currency->value.')'" name="foreignAmount" for="foreignAmount">
                            <x-ui.input wire:model="foreignAmount" id="foreignAmount" type="number" min="0" step="0.01" />
                        </x-ui.field>
                        <x-ui.field label="Today's Rate" name="paymentRate" for="paymentRate" :help="'Rupees for 1 '.$order->currency->value">
                            <x-ui.input wire:model="paymentRate" id="paymentRate" type="number" min="0" step="0.0001" />
                        </x-ui.field>
                        <x-ledger.paid-from :value="$paidFrom" blank="Choose" />
                        <div class="sm:col-span-3">
                            <x-ui.error :messages="$errors->get('chargePaidFrom')" class="mb-2" />
                            <x-ui.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="payInCurrency">Record Payment</x-ui.button>
                        </div>
                    </form>
                </x-ui.card>
            @endif
        </div>
    </div>

    @if ($canCancel)
        <x-ui.modal name="cancel-po-form" max-width="sm">
            <form wire:submit="cancelOrder" class="p-6">
                <h2 class="text-lg font-semibold text-ink">Cancel This Order?</h2>
                <p class="mt-2 text-sm text-ink-muted">This cannot be undone. Nothing has been received against it, so no stock or vendor balance changes.</p>
                <div class="mt-5">
                    <x-ui.field label="Reason" name="cancelReason" for="cancelReason" help="Optional">
                        <x-ui.input wire:model="cancelReason" id="cancelReason" />
                    </x-ui.field>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-po-form' })">Keep Order</x-ui.button>
                    <x-ui.button type="submit" variant="danger">Cancel Order</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif
</div>
