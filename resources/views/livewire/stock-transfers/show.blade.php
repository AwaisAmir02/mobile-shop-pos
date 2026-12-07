<?php

use App\Actions\StockTransfers;
use App\Livewire\Concerns\Toasts;
use App\Models\StockTransfer;
use App\Services\StockTransferPdfService;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One stock transfer (Round B, B2): send a draft, receive what arrived, cancel
 * it before it is received, or print its delivery note. Each line shows the
 * batches it left and what they became at the other branch.
 */
new #[Layout('layouts.app')] #[Title('Stock Transfer')] class extends Component
{
    use Toasts;

    public StockTransfer $transfer;

    /** @var array<int, string> line id => quantity that arrived */
    public array $received = [];

    public string $shortNote = '';
    public string $cancelReason = '';

    public function mount(StockTransfer $transfer): void
    {
        $this->transfer = $transfer;
    }

    public function send(): void
    {
        $this->transfer = StockTransfers::send($this->transfer, Auth::id());
        $this->toastSuccess($this->transfer->reference().' sent. Its stock has left '.$this->transfer->fromBranch?->name.' and joins '.$this->transfer->toBranch?->name.' once received.');
    }

    public function openReceive(): void
    {
        $this->received = $this->transfer->lines->mapWithKeys(fn ($line) => [$line->id => (string) $line->quantity])->all();
        $this->shortNote = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'receive-transfer');
    }

    public function receive(): void
    {
        $this->transfer = StockTransfers::receive($this->transfer, $this->received, $this->shortNote, Auth::id());
        $this->dispatch('close-modal', name: 'receive-transfer');
        $short = $this->transfer->lines->contains(fn ($line) => (float) $line->shortQuantity() > 0);
        $this->toastSuccess($this->transfer->reference().' received at '.$this->transfer->toBranch?->name.'.'.($short ? ' What didn\'t arrive was written off.' : ''));
    }

    public function cancel(): void
    {
        $wasSent = $this->transfer->isSent();
        $this->transfer = StockTransfers::cancel($this->transfer, $this->cancelReason, Auth::id());
        $this->dispatch('close-modal', name: 'cancel-transfer');
        $this->toastSuccess($this->transfer->reference().' cancelled.'.($wasSent ? ' Its stock is back at '.$this->transfer->fromBranch?->name.'.' : ''));
    }

    public function deliveryNote(): StreamedResponse
    {
        return app(StockTransferPdfService::class)->download($this->transfer);
    }

    public function with(): array
    {
        $this->transfer->load(['lines.slices.batch', 'lines.slices.receivedBatch', 'fromBranch', 'toBranch', 'user', 'sender', 'receiver']);
        $own = BranchContext::current()->restrictedBranchId();

        return [
            'maySend' => $own === null || $own === (int) $this->transfer->from_branch_id,
            'mayReceive' => $own === null || $own === (int) $this->transfer->to_branch_id,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('stock-transfers.index') }}" back-label="Stock Transfers" :subtitle="$transfer->fromBranch?->name.' to '.$transfer->toBranch?->name">{{ $transfer->reference() }}</x-ui.page-header>
    </x-slot>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Items" class="lg:col-span-2">
            <x-slot name="actions">
                <div class="flex flex-wrap gap-2">
                    @if ($transfer->isSent() || $transfer->isReceived())
                        <x-ui.button size="sm" variant="secondary" wire:click="deliveryNote" data-delivery-note>Delivery note</x-ui.button>
                    @endif
                    @if ($transfer->isDraft() && $maySend)
                        <x-ui.button size="sm" variant="secondary" href="{{ route('stock-transfers.edit', $transfer) }}" wire:navigate>Change</x-ui.button>
                        <x-ui.button size="sm" wire:click="send" data-send-transfer>Send</x-ui.button>
                    @endif
                    @if ($transfer->isSent() && $mayReceive)
                        <x-ui.button size="sm" wire:click="openReceive" data-receive-transfer>Receive</x-ui.button>
                    @endif
                </div>
            </x-slot>
            @error('transfer')<p class="mb-3 text-sm text-danger">{{ $message }}</p>@enderror
            @error('lines')<p class="mb-3 text-sm text-danger">{{ $message }}</p>@enderror
            <ul class="divide-y divide-line">
                @foreach ($transfer->lines as $line)
                    <li class="py-3 text-sm" wire:key="line-{{ $line->id }}">
                        <div class="flex justify-between gap-3">
                            <span class="font-semibold text-ink">{{ $line->product_name }}</span>
                            <span class="shrink-0 tabular-nums text-ink">{{ $line->quantityLabel() }}{{ $line->quantity_received !== null ? ' sent · '.$line->unit->amount($line->quantity_received).' received' : '' }}</span>
                        </div>
                        @error('lines.'.$line->id)<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                        @if ($line->note)<p class="mt-1 text-xs text-warning">{{ $line->note }}</p>@endif
                        @foreach ($line->slices as $slice)
                            <p class="mt-1 text-xs text-ink-faint" data-slice="{{ $slice->id }}">
                                {{ $line->unit->amount($slice->quantity) }} from {{ $slice->batch?->isOpening() ? 'opening stock' : 'the batch stocked '.$slice->batch?->stock_date?->format('d M Y') }}{{ $slice->batch?->expiry_date ? ', expires '.$slice->batch->expiry_date->format('d M Y') : '' }}{{ $slice->cost_price !== null ? ' at Rs '.number_format($slice->cost_price, 2) : '' }}
                            </p>
                        @endforeach
                    </li>
                @endforeach
            </ul>
            @if (! $transfer->isDraft() && ! $transfer->isCancelled())
                <div class="mt-3 flex justify-between border-t border-line pt-3 text-sm font-bold text-ink"><span>Value at cost</span><span class="tabular-nums">Rs {{ number_format($transfer->value(), 2) }}</span></div>
            @endif
        </x-ui.card>

        <x-ui.card title="Details">
            <dl class="space-y-2 text-sm">
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Status</dt><dd><x-ui.badge :variant="$transfer->status->badge()">{{ $transfer->status->label() }}</x-ui.badge></dd></div>
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">From</dt><dd class="text-ink">{{ $transfer->fromBranch?->name }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">To</dt><dd class="text-ink">{{ $transfer->toBranch?->name }}</dd></div>
                <div class="flex justify-between gap-3"><dt class="text-ink-faint">Made</dt><dd class="text-ink">{{ $transfer->created_at->format('d M Y') }}{{ $transfer->user ? ' by '.$transfer->user->name : '' }}</dd></div>
                @if ($transfer->sent_on)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Sent</dt><dd class="text-ink">{{ $transfer->sent_on->format('d M Y') }}{{ $transfer->sender ? ' by '.$transfer->sender->name : '' }}</dd></div>
                @endif
                @if ($transfer->received_on)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Received</dt><dd class="text-ink">{{ $transfer->received_on->format('d M Y') }}{{ $transfer->receiver ? ' by '.$transfer->receiver->name : '' }}</dd></div>
                @endif
                @if ($transfer->note)
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Note</dt><dd class="text-ink">{{ $transfer->note }}</dd></div>
                @endif
                @if ($transfer->isCancelled())
                    <div class="flex justify-between gap-3"><dt class="text-ink-faint">Cancelled</dt><dd class="text-ink">{{ $transfer->cancelled_at?->format('d M Y') }}{{ $transfer->cancel_reason ? ': '.$transfer->cancel_reason : '' }}</dd></div>
                @endif
            </dl>
            @if ($transfer->isSent())
                <p class="mt-4 text-xs text-ink-faint">On its way: it has left {{ $transfer->fromBranch?->name }} and can't be sold at either branch until {{ $transfer->toBranch?->name }} receives it.</p>
            @endif
            @if ($transfer->status->canBeCancelled() && $maySend)
                <div class="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
                    <x-ui.button size="sm" variant="danger-outline" x-on:click="$dispatch('open-modal', { name: 'cancel-transfer' })" data-cancel-transfer>Cancel transfer</x-ui.button>
                </div>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="receive-transfer" max-width="lg">
        <form wire:submit="receive" class="p-6">
            <h2 class="text-lg font-bold text-ink">Receive {{ $transfer->reference() }}</h2>
            <p class="mt-1 text-sm text-ink-muted">What arrived at {{ $transfer->toBranch?->name }}. It joins their stock with its original dates, so it sells in the same order. Anything short is written off.</p>
            <ul class="mt-4 divide-y divide-line">
                @foreach ($transfer->lines as $line)
                    <li class="flex items-center justify-between gap-3 py-2 text-sm">
                        <span class="min-w-0"><span class="font-semibold text-ink">{{ $line->product_name }}</span> <span class="text-ink-faint">sent {{ $line->quantityLabel() }}</span>@error('received.'.$line->id)<span class="block text-xs text-danger">{{ $message }}</span>@enderror</span>
                        <input type="number" min="0" step="any" wire:model="received.{{ $line->id }}" aria-label="Quantity of {{ $line->product_name }} that arrived" class="w-24 rounded-lg border-line-strong bg-surface py-1.5 text-right text-sm text-ink" />
                    </li>
                @endforeach
            </ul>
            <div class="mt-4">
                <x-ui.field label="If anything is short, what happened" name="shortNote" for="shortNote">
                    <x-ui.input wire:model="shortNote" id="shortNote" maxlength="200" />
                </x-ui.field>
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'receive-transfer' })">Back</x-ui.button>
                <x-ui.button type="submit" data-confirm-receive>Receive</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-transfer" max-width="sm">
        <form wire:submit="cancel" class="p-6">
            <h2 class="text-lg font-bold text-ink">Cancel {{ $transfer->reference() }}</h2>
            @if ($transfer->isSent())
                <p class="mt-1 text-sm text-ink-muted">Its stock goes back into the batches it left at {{ $transfer->fromBranch?->name }}.</p>
            @endif
            <div class="mt-4">
                <x-ui.field label="Why" name="cancelReason" for="cancelReason">
                    <x-ui.input wire:model="cancelReason" id="cancelReason" maxlength="255" />
                </x-ui.field>
            </div>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-transfer' })">Back</x-ui.button>
                <x-ui.button type="submit" variant="danger" data-confirm-cancel>Cancel Transfer</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
