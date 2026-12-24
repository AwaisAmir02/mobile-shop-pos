<?php

use App\Actions\OrderConfirmations;
use App\Livewire\Concerns\Toasts;
use App\Models\Sale;
use App\Models\StoreOrder;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\ParcelRefusals;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * Whether the buyer of an online-store order or a social sale confirmed it
 * (App\Actions\OrderConfirmations), with their refusals and returns before.
 * Pass storeOrderId or saleId; a sale made from a store order is asked about
 * on that order.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public ?int $storeOrderId = null;

    #[Locked]
    public ?int $saleId = null;

    /** The wa.me link once asked without WhatsApp messaging, for the shop to send. */
    public ?string $shareUrl = null;

    public function ask(CustomerNotifications $notifications): void
    {
        abort_unless(Auth::user()->hasAccessTo($this->storeOrderId ? 'online-orders' : 'sales'), 403);

        $order = $this->order();
        $result = OrderConfirmations::ask($order, Auth::id(), $notifications);

        if ($result['sent']) {
            $this->shareUrl = null;
            $this->toastSuccess('Sent on WhatsApp. The answer shows here.');

            return;
        }

        $this->shareUrl = OrderConfirmations::shareUrl($result['confirmation'], $order);

        if ($result['error'] !== null) {
            $this->toastError('WhatsApp could not send it ('.$result['error'].'). Send the link from your own WhatsApp instead.');
        }
    }

    protected function order(): StoreOrder|Sale
    {
        return $this->storeOrderId
            ? StoreOrder::findOrFail($this->storeOrderId)
            : OrderConfirmations::forSale(Sale::with('delivery', 'customer')->findOrFail($this->saleId));
    }

    public function with(): array
    {
        $order = $this->order();
        $phone = OrderConfirmations::phoneFor($order);

        return [
            'enabled' => OrderConfirmations::enabled(Auth::user()->shop),
            'open' => OrderConfirmations::isOpen($order),
            'confirmation' => OrderConfirmations::find($order),
            'phone' => $phone,
            'flag' => ParcelRefusals::forPhone($order->shop_id, $phone, $order instanceof Sale ? $order->id : $order->sale_id),
        ];
    }
}; ?>

<div>
@if ($enabled)
<div class="rounded-xl border border-line px-4 py-3 text-sm" data-order-confirmation-panel>
    <div class="flex flex-wrap items-center justify-between gap-2">
        <p class="font-medium text-ink">Buyer confirmation</p>
        @if ($confirmation)
            <x-ui.badge :variant="$confirmation->status->badge()" data-confirmation-status="{{ $confirmation->status->value }}">{{ $confirmation->status->label() }}</x-ui.badge>
        @endif
    </div>

    <x-shipments.risk-flag :flag="$flag" class="mt-2" />

    @if ($confirmation)
        <p class="mt-1 text-xs text-ink-faint">
            Asked {{ $confirmation->asked_at->diffForHumans() }}{{ $confirmation->sent_by_whatsapp ? ' on WhatsApp' : '' }}@if ($confirmation->answered_at),
            answered {{ $confirmation->answered_at->diffForHumans() }}@endif.
        </p>
    @else
        <p class="mt-1 text-xs text-ink-faint">Send the buyer a link to confirm or cancel before you ship.</p>
    @endif

    @if ($open && $phone === null)
        <p class="mt-2 text-xs text-ink-muted">Add a phone number to the order to ask.</p>
    @elseif ($open)
        <div class="mt-3 flex flex-wrap gap-2">
            <x-ui.button size="sm" variant="secondary" wire:click="ask" wire:loading.attr="disabled" data-ask-confirmation>
                {{ $confirmation ? 'Ask again' : 'Ask to confirm' }}
            </x-ui.button>
            @if ($shareUrl)
                <x-ui.button size="sm" :href="$shareUrl" target="_blank" rel="noopener" data-confirmation-share>Send on WhatsApp</x-ui.button>
            @endif
        </div>
    @endif
    <x-ui.error :messages="$errors->get('confirmation')" class="mt-2" />
</div>
@endif
</div>
