<?php

use App\Actions\Bins;
use App\Actions\DeliveryProofs;
use App\Actions\LoadSheets;
use App\Actions\SalesOrders;
use App\Enums\CompanyTool;
use App\Enums\DeliveryProofKind;
use App\Enums\ShopScreen;
use App\Enums\WholesaleTool;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\SalesOrder;
use App\Models\WorkOrder;
use App\Services\DeliveryChallanPdfService;
use App\Support\BookingSettings;
use App\Support\BranchContext;
use App\Support\CustomerDuesStatement;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One order: deliver it (it becomes a sale), with who took it and an optional
 * photo or signature (DeliveryProofs), take it off the van, cancel it, or
 * print its challan.
 */
new #[Layout('layouts.app')] #[Title('Order')] class extends Component
{
    use ChoosesPaymentSource, Toasts, WithFileUploads;

    public SalesOrder $order;

    /** @var array<int, string> line id => quantity delivered */
    public array $delivered = [];

    public string $collected = '';
    public string $cancelReason = '';
    public string $receivedBy = '';
    public string $signature = '';

    /** @var TemporaryUploadedFile|null */
    public $proofPhoto = null;

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(SalesOrder $order): void
    {
        $this->order = $order;
    }

    public function openDeliver(): void
    {
        $this->delivered = $this->order->lines->mapWithKeys(fn ($line) => [$line->id => (string) $line->quantity])->all();
        $this->collected = '';
        $this->paidFrom = 'cash';
        $this->receivedBy = '';
        $this->signature = '';
        $this->proofPhoto = null;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'deliver-order');
    }

    public function deliver(): void
    {
        $this->validate([
            'collected' => ['nullable', 'numeric', 'min:0'],
            'delivered.*' => ['nullable', 'numeric', 'min:0'],
            'receivedBy' => ['nullable', 'string', 'max:120'],
            'proofPhoto' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144'],
            'signature' => ['nullable', 'string', 'max:420000'],
        ], [], ['collected' => 'amount collected', 'receivedBy' => 'received by', 'proofPhoto' => 'photo']);
        [$method, $accountId] = $this->paidFromParts();

        $sale = DeliveryProofs::deliver(
            $this->order,
            $this->delivered,
            (float) ($this->collected ?: 0),
            $method,
            $accountId,
            Auth::id(),
            (bool) Auth::user()->shop?->usesTool(WholesaleTool::Schemes),
            $this->receivedBy,
            $this->proofPhoto,
            $this->signature ?: null,
            required: false,
        );
        $this->proofPhoto = null;

        $this->dispatch('close-modal', name: 'deliver-order');
        $this->order = $this->order->fresh();
        $this->toastSuccess('Delivered: '.$sale->invoiceNumber().' for Rs '.number_format((float) $sale->total, 2).($sale->amountDue() > 0 ? ', Rs '.number_format($sale->amountDue(), 2).' on credit.' : ', paid in full.'));
    }

    public function bringBack(): void
    {
        LoadSheets::bringBack($this->order);
        $this->order = $this->order->fresh();
        $this->toastSuccess('Taken off the van. It stays booked for another day.');
    }

    public function cancel(): void
    {
        SalesOrders::cancel($this->order, $this->cancelReason);
        $this->dispatch('close-modal', name: 'cancel-order');
        $this->order = $this->order->fresh();
        $this->toastSuccess('Order cancelled. Its stock is free again.');
    }

    public function challan(): StreamedResponse
    {
        return app(DeliveryChallanPdfService::class)->download($this->order);
    }

    public function with(): array
    {
        $this->order->load(['lines', 'customer', 'booker', 'deliveryRoute', 'loadSheet', 'sale']);

        return [
            // Work orders a factory is making for it.
            'pickList' => $this->order->isOpen() && Auth::user()->shop?->usesTool(CompanyTool::Warehouse) ? Bins::pickList(
                (int) $this->order->shop_id,
                (int) ($this->order->branch_id ?? BranchContext::current()->recordingBranchIdFor((int) $this->order->shop_id)),
                $this->order->lines->groupBy('product_id')->map(fn ($lines) => Quantity::sum($lines->pluck('quantity')->all()))->all(),
            ) : [],
            'workOrders' => Auth::user()->shop?->usesTool(CompanyTool::ProductionPlanning) && Auth::user()->hasAccessTo(ShopScreen::Production)
                ? WorkOrder::query()->with('product')->where('sales_order_id', $this->order->id)->orderBy('number')->get()
                : collect(),
            'owed' => $this->order->customer ? CustomerDuesStatement::for($this->order->customer)->total() : 0.0,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('sales-orders.index') }}" back-label="Orders" :subtitle="$order->customer?->displayName()">{{ $order->number() }}</x-ui.page-header>
    </x-slot>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Items" class="lg:col-span-2">
            <x-slot name="actions">
                <div class="flex flex-wrap gap-2">
                    <x-ui.button size="sm" variant="secondary" wire:click="challan" data-challan>Delivery challan</x-ui.button>
                    @if ($order->isOpen())
                        <x-ui.button size="sm" variant="secondary" href="{{ route('sales-orders.edit', $order) }}" wire:navigate>Change</x-ui.button>
                        <x-ui.button size="sm" wire:click="openDeliver" data-deliver>Delivered</x-ui.button>
                    @endif
                </div>
            </x-slot>
            <ul class="divide-y divide-line">
                @foreach ($order->lines as $line)
                    <li class="flex justify-between gap-3 py-2 text-sm">
                        <span class="min-w-0"><span class="font-semibold text-ink">{{ $line->product_name }}</span> <span class="text-ink-faint">× {{ $line->quantityLabel() }} @ Rs {{ number_format($line->unit_price, 2) }}{{ (float) $line->discount > 0 ? ' less Rs '.number_format($line->discount, 2) : '' }}</span></span>
                        <span class="shrink-0 font-semibold tabular-nums text-ink">Rs {{ number_format($line->lineTotal(), 2) }}</span>
                    </li>
                @endforeach
            </ul>
            <div class="mt-3 flex justify-between border-t border-line pt-3 text-sm font-bold text-ink"><span>Order value</span><span class="tabular-nums">Rs {{ number_format($order->estimated_total, 2) }}</span></div>
        </x-ui.card>

        <x-ui.card title="Details">
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Status</dt><dd class="font-semibold text-ink">{{ $order->statusLabel() }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Booked</dt><dd class="text-ink">{{ $order->order_date->format('d M Y') }}{{ $order->booker ? ' by '.$order->booker->name : '' }}</dd></div>
                @if ($map = $order->bookedMapUrl())
                    <div class="flex justify-between gap-3" data-booked-location>
                        <dt class="text-ink-faint">Booked at</dt>
                        <dd class="text-right text-ink">
                            <a href="{{ $map }}" target="_blank" rel="noopener" class="text-link hover:underline">See on map</a>
                            <span class="block text-xs text-ink-faint">
                                {{ $order->booked_located_at?->timezone(BookingSettings::TIMEZONE)->format('d M, g:i a') }}
                                {{ $order->booked_accuracy_m !== null ? ' · within '.$order->booked_accuracy_m.' m' : '' }}
                            </span>
                        </dd>
                    </div>
                @endif
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Deliver on</dt><dd class="text-ink">{{ $order->delivery_date?->format('d M Y') ?? '—' }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Route</dt><dd class="text-ink">{{ $order->deliveryRoute?->name ?? '—' }}</dd></div>
                @if ($order->loadSheet)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Van</dt><dd><a href="{{ route('load-sheets.show', $order->loadSheet) }}" wire:navigate class="text-link hover:underline">{{ $order->loadSheet->number() }}</a></dd></div>
                @endif
                @if ($order->sale)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Sale</dt><dd><a href="{{ route('sales.show', $order->sale) }}" wire:navigate class="text-link hover:underline">{{ $order->sale->invoiceNumber() }}</a></dd></div>
                @endif
                @if ($workOrders->isNotEmpty())
                    <div class="flex justify-between gap-3" data-work-orders><dt class="text-ink-faint">Being made</dt><dd class="text-right text-ink">@foreach ($workOrders as $workOrder)<a href="{{ route('work-orders.show', $workOrder) }}" wire:navigate class="block text-link hover:underline">{{ $workOrder->reference() }}, {{ $workOrder->product?->name }} ({{ strtolower($workOrder->status->label()) }})</a>@endforeach</dd></div>
                @endif
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Customer owes now</dt><dd class="tabular-nums text-ink">Rs {{ number_format($owed, 2) }}</dd></div>
                @if ($order->received_by)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Received by</dt><dd class="text-ink" data-received-by>{{ $order->received_by }}</dd></div>
                @endif
                @if ($order->proof_photo_path || $order->proof_signature_path)
                    <div class="flex justify-between gap-3" data-delivery-proof>
                        <dt class="text-ink-faint">Proof</dt>
                        <dd class="flex gap-3">
                            @foreach (DeliveryProofKind::cases() as $kind)
                                @if (DeliveryProofs::has($order, $kind))
                                    <a href="{{ route('sales-orders.proof', [$order, $kind->value]) }}" target="_blank" class="text-link hover:underline">{{ $kind->label() }}</a>
                                @endif
                            @endforeach
                        </dd>
                    </div>
                @endif
                @if ($order->cancel_reason)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Cancelled</dt><dd class="text-ink">{{ $order->cancel_reason }}</dd></div>
                @endif
            </dl>
            @if ($order->isOpen())
                <div class="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
                    @if ($order->load_sheet_id)
                        <x-ui.button size="sm" variant="secondary" wire:click="bringBack" data-bring-back>Not delivered</x-ui.button>
                    @endif
                    <x-ui.button size="sm" variant="danger-outline" x-on:click="$dispatch('open-modal', { name: 'cancel-order' })">Cancel order</x-ui.button>
                </div>
            @endif
        </x-ui.card>
    </div>

    @if ($pickList !== [])
        <div class="mt-6">@include('livewire.warehouse.partials.pick-list')</div>
    @endif

    <x-ui.modal name="deliver-order" max-width="lg">
        <form wire:submit="deliver" class="p-6">
            <h2 class="text-lg font-bold text-ink">Delivered</h2>
            <p class="mt-1 text-sm text-ink-muted">What was handed over. Anything refused comes back into stock as unsold. It becomes a sale today.</p>
            <ul class="mt-4 divide-y divide-line">
                @foreach ($order->lines as $line)
                    <li class="flex items-center justify-between gap-3 py-2 text-sm">
                        <span class="min-w-0"><span class="font-semibold text-ink">{{ $line->product_name }}</span> <span class="text-ink-faint">ordered {{ $line->quantityLabel() }}</span>@error('delivered.'.$line->id)<span class="block text-xs text-danger">{{ $message }}</span>@enderror</span>
                        <input type="number" min="0" step="any" wire:model="delivered.{{ $line->id }}" aria-label="Delivered quantity of {{ $line->product_name }}" class="w-24 rounded-lg border-line-strong bg-surface py-1.5 text-right text-sm text-ink" />
                    </li>
                @endforeach
            </ul>
            <div class="mt-4 space-y-4">
                <x-ui.field label="Money collected (Rs)" name="collected" for="collected" help="Blank or 0 if it is all on credit">
                    <x-ui.input wire:model="collected" id="collected" type="number" min="0" step="0.01" />
                </x-ui.field>
                <x-ledger.paid-from :value="$paidFrom" label="Received Into" />
                <details class="rounded-xl border border-line p-3" data-proof-fields>
                    <summary class="cursor-pointer text-sm font-semibold text-ink">Proof of delivery (optional)</summary>
                    <div class="mt-3 space-y-4">
                        <x-ui.field label="Received by" name="receivedBy" for="receivedBy">
                            <x-ui.input wire:model="receivedBy" id="receivedBy" maxlength="120" />
                        </x-ui.field>
                        <x-ui.field label="Photo" name="proofPhoto" for="proofPhoto" help="Of the signed challan or the goods handed over">
                            <input type="file" wire:model="proofPhoto" id="proofPhoto" accept="image/*" class="block w-full text-sm text-ink-muted" />
                        </x-ui.field>
                        <x-ui.signature-pad property="signature" />
                        @error('signature')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                    </div>
                </details>
                @error('proof')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                @error('deliver')<p class="text-sm text-danger">{{ $message }}</p>@enderror
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'deliver-order' })">Back</x-ui.button>
                <x-ui.button type="submit" data-confirm-deliver>Save Delivery</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-order" max-width="sm">
        <form wire:submit="cancel" class="p-6">
            <h2 class="text-lg font-bold text-ink">Cancel {{ $order->number() }}</h2>
            <div class="mt-4">
                <x-ui.field label="Why" name="cancelReason" for="cancelReason">
                    <x-ui.input wire:model="cancelReason" id="cancelReason" maxlength="255" />
                </x-ui.field>
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-order' })">Back</x-ui.button>
                <x-ui.button type="submit" variant="danger">Cancel Order</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
