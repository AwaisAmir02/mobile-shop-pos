<?php

use App\Enums\SubscriptionPaymentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\SubscriptionPayment;
use App\Services\Billing\SubscriptionPaymentService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Payments')] class extends Component
{
    use Toasts, WithPagination;

    #[Url]
    public string $status = 'pending';

    public ?int $rejectingId = null;
    public string $rejectReason = '';

    protected function authorizeSuperAdmin(): void
    {
        abort_unless(Auth::user()?->is_super_admin, 403);
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function confirm(int $id, SubscriptionPaymentService $payments): void
    {
        $this->authorizeSuperAdmin();

        try {
            $payment = $payments->confirm(SubscriptionPayment::findOrFail($id), Auth::id());
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toastSuccess($payment->shopAddon ? 'Payment confirmed — '.$payment->shopAddon->name.' is now active for '.$payment->shop->name.'.' : 'Payment confirmed — '.$payment->shop->name.' is now active.');
    }

    public function openReject(int $id): void
    {
        $this->authorizeSuperAdmin();
        $this->resetValidation();
        $this->rejectingId = $id;
        $this->rejectReason = '';
        $this->dispatch('open-modal', name: 'reject-payment');
    }

    public function reject(SubscriptionPaymentService $payments): void
    {
        $this->authorizeSuperAdmin();

        $this->validate(['rejectReason' => ['required', 'string', 'min:5', 'max:500']], [], ['rejectReason' => 'reason']);

        try {
            $payments->reject(SubscriptionPayment::findOrFail($this->rejectingId), Auth::id(), $this->rejectReason);
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->dispatch('close-modal', name: 'reject-payment');
        $this->reset(['rejectingId', 'rejectReason']);
        $this->toastSuccess('Payment rejected. The shop owner will see your reason.');
    }

    public function with(): array
    {
        $this->authorizeSuperAdmin();

        return [
            'payments' => SubscriptionPayment::query()
                ->with(['shop.plan', 'invoice', 'reviewer', 'shopAddon'])
                ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
                ->orderByRaw('submitted_at IS NULL')
                ->latest('submitted_at')
                ->latest('id')
                ->paginate(20),
            'pendingCount' => SubscriptionPayment::where('status', SubscriptionPaymentStatus::Pending->value)->whereNotNull('submitted_at')->count(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>Payments</x-ui.page-header>
    </x-slot>

    <x-ui.card title="Plan payments" description="Bank transfers for signups, trials and renewals, each with the slip the shop uploaded. Confirming marks the invoice paid and starts the paid period (unlocking a locked shop) — or activates the add-on, for add-on payments. Tell shops verification can take up to a day.">
        <x-slot name="actions">
            <x-ui.select wire:model.live="status" class="w-44" aria-label="Filter by status">
                <option value="pending">Pending ({{ $pendingCount }} to review)</option>
                <option value="confirmed">Confirmed</option>
                <option value="rejected">Rejected</option>
                <option value="cancelled">Cancelled</option>
                <option value="all">All</option>
            </x-ui.select>
        </x-slot>

        @if ($payments->isEmpty())
            <x-ui.empty-state title="Nothing here" description="Payments appear when a shop pays for its plan, a renewal or an add-on." />
        @else
            <x-ui.table stack :headers="['Shop', 'For', 'Invoice', 'Amount', 'Reference', 'Status', '']">
                @foreach ($payments as $payment)
                    <x-ui.table-row wire:key="payment-{{ $payment->id }}">
                        <x-ui.table-cell primary>
                            @if ($payment->shop)
                                <a href="{{ route('admin.shops.show', $payment->shop) }}" wire:navigate class="font-medium text-link hover:underline">{{ $payment->shop->name }}</a>
                                <p class="text-xs text-ink-faint">{{ $payment->shop->email }} · {{ $payment->shop->phone }}</p>
                            @else
                                {{-- A purged shop: its billing records stay, with its name (App\Actions\DeleteShop). --}}
                                <span class="font-medium text-ink">{{ $payment->shop_name ?? 'Deleted shop' }}</span>
                                <p class="text-xs text-ink-faint">Shop deleted</p>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="For">
                            @if ($payment->shopAddon)
                                <span class="font-medium text-ink">{{ $payment->shopAddon->name }}</span>
                                <p class="text-xs text-ink-faint">Add-on</p>
                            @else
                                {{ $payment->shop?->plan?->name ?? '—' }}
                                <p class="text-xs text-ink-faint">Plan</p>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Invoice">{{ $payment->invoice->invoice_number }}</x-ui.table-cell>
                        <x-ui.table-cell label="Amount" class="font-semibold text-ink">Rs {{ number_format((float) $payment->amount, 2) }}</x-ui.table-cell>
                        <x-ui.table-cell label="Reference">
                            @if ($payment->reference)
                                <span class="font-mono text-xs">{{ $payment->reference }}</span>
                                <p class="text-xs text-ink-faint">{{ $payment->submitted_at?->diffForHumans() }}</p>
                                @if ($payment->proof_path)
                                    <a href="{{ route('admin.payments.proof', $payment) }}" target="_blank" rel="noopener" class="text-xs font-semibold text-link hover:underline">View screenshot</a>
                                @endif
                            @else
                                <span class="text-xs text-ink-faint">Not submitted yet</span>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Status">
                            <x-ui.badge :variant="$payment->status->badge()">{{ $payment->status->label() }}</x-ui.badge>
                            @if ($payment->rejection_reason)
                                <p class="mt-1 max-w-[14rem] text-xs text-ink-faint">{{ $payment->rejection_reason }}</p>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell actions>
                            @if ($payment->status === SubscriptionPaymentStatus::Pending && $payment->shop)
                                <div class="flex justify-end gap-1">
                                    <x-ui.button size="sm" wire:click="confirm({{ $payment->id }})" confirm="Confirm Rs {{ number_format((float) $payment->amount, 2) }} received from {{ $payment->shop->name }}? This marks the invoice paid and activates the shop.">Confirm</x-ui.button>
                                    <x-ui.button size="sm" variant="ghost" wire:click="openReject({{ $payment->id }})">Reject</x-ui.button>
                                </div>
                            @elseif ($payment->reviewer)
                                <p class="text-right text-xs text-ink-faint">by {{ $payment->reviewer->name }}<br>{{ $payment->reviewed_at?->format('d M Y') }}</p>
                            @endif
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>

            <div class="mt-4">{{ $payments->links() }}</div>
        @endif
    </x-ui.card>

    <x-ui.modal name="reject-payment" max-width="md">
        <form wire:submit="reject" class="p-6">
            <h2 class="text-lg font-semibold text-ink">Reject payment</h2>
            <p class="mt-1 text-sm text-ink-faint">The shop owner sees this reason and can submit again.</p>
            <x-ui.field label="Reason" name="rejectReason" for="rejectReason" class="mt-5">
                <x-ui.input wire:model="rejectReason" id="rejectReason" maxlength="500" placeholder="e.g. No transfer found with this reference" />
            </x-ui.field>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button variant="secondary" x-on:click="$dispatch('close-modal', { name: 'reject-payment' })">Cancel</x-ui.button>
                <x-ui.button type="submit" variant="danger" wire:loading.attr="disabled" wire:target="reject">Reject</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
