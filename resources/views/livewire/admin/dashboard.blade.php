<?php

use App\Actions\ShopLifecycle;
use App\Livewire\Concerns\Toasts;
use App\Models\Shop;
use App\Services\Billing\BillingCycle;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Shops')] class extends Component
{
    use Toasts;
    use WithPagination;

    public string $search = '';

    /** Which shops are listed (App\Enums\ShopStatus): open ones (active and inactive) unless asked; closed ones only on their own. */
    public string $show = 'open';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingShow(): void
    {
        $this->resetPage();
    }

    /** The quick pause from the list; closing, reopening and deleting are on the shop's page. */
    public function toggleActive(int $id): void
    {
        abort_unless(auth()->user()?->is_super_admin, 403);
        $shop = Shop::findOrFail($id);

        try {
            $shop = $shop->deactivated_at ? ShopLifecycle::activate($shop, auth()->user()) : ShopLifecycle::deactivate($shop, auth()->user());
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->toastSuccess($shop->deactivated_at ? $shop->name.' is now inactive. Nobody there can sign in.' : $shop->name.' is active again.');
    }

    public function with(): array
    {
        return [
            'cycle' => app(BillingCycle::class),
            'shops' => Shop::query()
                ->with('plan')
                ->withCount(['products', 'users'])
                ->when($this->search, fn ($query) => $query->where('name', 'like', "%{$this->search}%"))
                ->when($this->show === 'open', fn ($query) => $query->open())
                ->when($this->show === 'active', fn ($query) => $query->open()->whereNull('deactivated_at'))
                ->when($this->show === 'inactive', fn ($query) => $query->open()->whereNotNull('deactivated_at'))
                ->when($this->show === 'closed', fn ($query) => $query->closed())
                ->latest()
                ->paginate(10),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <div class="flex items-center justify-between">
            <x-ui.page-header>Shops</x-ui.page-header>
            <x-ui.button href="{{ route('admin.shops.create') }}" wire:navigate>
                    <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" />
                    </svg>
                    Create Shop
                </x-ui.button>
        </div>
    </x-slot>

    @php($lastBackup = \App\Models\BackupRun::lastSuccessful())
    @php($backupStale = \App\Models\BackupRun::isStale())
    <a href="{{ route('admin.backups') }}" wire:navigate @class([
        'mb-4 flex items-center justify-between gap-3 rounded-xl border px-4 py-3 text-sm',
        'border-danger/20 bg-danger-soft text-danger' => $backupStale,
        'border-success/20 bg-success-soft text-success' => ! $backupStale,
    ])>
        <span>
            <span class="font-semibold">{{ $backupStale ? 'Backups need attention.' : 'Backups OK.' }}</span>
            Last successful backup: {{ $lastBackup ? $lastBackup->finished_at->diffForHumans() : 'never' }}
        </span>
        <span class="font-semibold underline">View backups</span>
    </a>

    <div class="mb-4 flex flex-wrap gap-3">
        <x-ui.input wire:model.live.debounce.400ms="search" type="search" placeholder="Search shops…" class="sm:max-w-xs" />
        <x-ui.select wire:model.live="show" class="w-44" aria-label="Which shops">
            <option value="open">Open shops</option>
            <option value="active">Active only</option>
            <option value="inactive">Inactive only</option>
            <option value="closed">Closed</option>
        </x-ui.select>
    </div>

    @if ($shops->isEmpty())
        <x-ui.empty-state
            title="No shops yet"
            description="Create your first shop to onboard a client."
        >
            <x-slot name="action">
                <x-ui.button href="{{ route('admin.shops.create') }}" wire:navigate>Create Shop</x-ui.button>
            </x-slot>
        </x-ui.empty-state>
    @else
        <x-ui.table stack :headers="['Shop', 'Plan', 'Status', 'Start Date', 'Renewal', 'Products', 'Users', '']">
            @foreach ($shops as $shop)
                <x-ui.table-row wire:key="shop-{{ $shop->id }}">
                    <x-ui.table-cell primary class="font-medium text-ink">
                        <a href="{{ route('admin.shops.show', $shop) }}" wire:navigate class="hover:underline">
                            {{ $shop->name }}
                        </a>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Plan">
                        {{ $shop->plan?->name ?? $shop->plan_type?->label() ?? '—' }}
                        @if ($shop->plan && $shop->plan_type)
                            <span class="text-xs text-ink-faint">· {{ $shop->plan_type->label() }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Status">
                        @if ($shop->status() !== \App\Enums\ShopStatus::Active)
                            <x-ui.badge :variant="$shop->status()->badge()" class="mb-1" data-account-status>{{ $shop->status() === \App\Enums\ShopStatus::Closed ? 'Closed' : 'Account inactive' }}</x-ui.badge>
                        @endif
                        @php($shopPhase = $cycle->phase($shop))
                        @if ($shopPhase === \App\Enums\BillingPhase::Trial || $shopPhase === \App\Enums\BillingPhase::TrialEnded)
                            <x-ui.badge :variant="$shopPhase->badge()" data-trial-badge>{{ $shopPhase->label() }}</x-ui.badge>
                        @elseif ($shop->isSubscriptionActive())
                            <x-ui.badge variant="success">Active</x-ui.badge>
                        @else
                            <x-ui.badge variant="danger">Inactive</x-ui.badge>
                        @endif
                        @php($limitAlerts = collect(app(\App\Services\Billing\Entitlements::class)->meters($shop))->filter(fn ($meter) => $meter['over'] || ($meter['state'] === 'full' && $meter['key'] !== 'sales_per_month')))
                        @if ($limitAlerts->isNotEmpty())
                            <x-ui.badge variant="warning" class="mt-1" title="{{ $limitAlerts->pluck('label')->implode(', ') }}">{{ $limitAlerts->contains('key', 'sales_per_month') ? 'Over sales limit' : 'At plan limit' }}</x-ui.badge>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Start Date">{{ $shop->subscription_start_date?->format('d M Y') ?? '—' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Renewal">{{ $cycle->nextChargeDate($shop)?->format('d M Y') ?? '—' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Products">{{ $shop->products_count }}</x-ui.table-cell>
                    <x-ui.table-cell label="Users">{{ $shop->users_count }}</x-ui.table-cell>
                    <x-ui.table-cell actions align="right">
                        <div class="flex justify-end gap-1">
                            <x-ui.button href="{{ route('admin.shops.show', $shop) }}" wire:navigate size="sm" variant="ghost">View</x-ui.button>
                            @unless ($shop->isClosed())
                                <x-ui.row-actions label="Actions for {{ $shop->name }}">
                                    @if ($shop->deactivated_at)
                                        <x-ui.menu-item wire:click="toggleActive({{ $shop->id }})">Make active</x-ui.menu-item>
                                    @else
                                        <x-ui.menu-item wire:click="toggleActive({{ $shop->id }})" confirm="Make {{ $shop->name }} inactive? Everyone there is signed out until you make it active again." confirm-label="Make inactive">Make inactive</x-ui.menu-item>
                                    @endif
                                    <x-ui.menu-item href="{{ route('admin.shops.show', $shop) }}#overview">Close or delete…</x-ui.menu-item>
                                </x-ui.row-actions>
                            @endunless
                        </div>
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>

        <div class="mt-4">
            {{ $shops->links() }}
        </div>
    @endif
</div>
