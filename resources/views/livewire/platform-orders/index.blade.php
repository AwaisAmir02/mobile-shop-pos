<?php

use App\Actions\PlatformOrders;
use App\Actions\StoreConnections;
use App\Enums\StoreOrderStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\MenuItem;
use App\Models\StoreConnection;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Platform Orders (Food group P2): delivery-platform orders waiting to be
 * accepted (with the time left), their items matched to menu items, accepted
 * into the kitchen, then marked prepared and picked up (billed). The
 * connections themselves: a Channel API v1 connection with kitchen on, kept
 * for delivery apps (foodpanda once a partnership exists), manual accept by
 * default, auto-accept per connection. The shop's own website connects in
 * Settings › Integrations › Online Store and its orders are accepted from
 * Online Store Orders.
 */
new #[Layout('layouts.app')] #[Title('Platform Orders')] class extends Component
{
    use Toasts;

    public string $connectionName = '';
    /** @var array{token: string, secret: string, id: string}|null shown once */
    public ?array $issued = null;

    /** @var array<int|string, string> item id => menu item id */
    public array $matching = [];

    public string $rejectReason = '';
    public ?int $rejectingId = null;

    public function connect(): void
    {
        try {
            $made = StoreConnections::createForKitchen(Auth::user()->shop_id, $this->connectionName ?: 'Delivery app', Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->issued = ['token' => $made['token'], 'secret' => $made['secret'], 'id' => $made['connection']->public_id];
        $this->connectionName = '';
    }

    public function settings(int $id, bool $auto, int $minutes): void
    {
        try {
            StoreConnections::updateKitchenSettings(StoreConnection::findOrFail($id), $auto, $minutes);
            $this->toastSuccess('Saved.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function match(int $itemId): void
    {
        $this->attempt(fn () => PlatformOrders::mapItem(StoreOrderItem::findOrFail($itemId), (int) ($this->matching[$itemId] ?? 0)), 'Matched. Its next orders match by themselves.');
    }

    public function accept(int $id): void
    {
        $this->attempt(fn () => PlatformOrders::accept(StoreOrder::findOrFail($id), Auth::id()), 'Accepted and sent to the kitchen.');
    }

    public function askReject(int $id): void
    {
        $this->rejectingId = $id;
        $this->rejectReason = '';
        $this->dispatch('open-modal', name: 'platform-reject');
    }

    public function reject(): void
    {
        if (trim($this->rejectReason) === '') {
            $this->addError('rejectReason', 'Say why, for the platform.');

            return;
        }

        $this->attempt(fn () => PlatformOrders::reject(StoreOrder::findOrFail((int) $this->rejectingId), trim($this->rejectReason), Auth::id()), 'Rejected.');
        $this->dispatch('close-modal', name: 'platform-reject');
    }

    public function prepared(int $id): void
    {
        $this->attempt(fn () => PlatformOrders::prepared(StoreOrder::findOrFail($id)), 'Marked prepared.');
    }

    public function pickedUp(int $id): void
    {
        $this->attempt(fn () => PlatformOrders::pickedUp(StoreOrder::findOrFail($id), Auth::id()), 'Picked up and billed.');
    }

    protected function attempt(callable $action, string $done): void
    {
        try {
            $action();
            $this->toastSuccess($done);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $connections = StoreConnection::query()->where('to_kitchen', true)->whereNull('removed_at')->orderBy('name')->get();
        $ids = $connections->pluck('id');

        return [
            'connections' => $connections,
            'waiting' => StoreOrder::query()->with(['items', 'connection'])->whereIn('store_connection_id', $ids)->where('status', StoreOrderStatus::Pending->value)->orderBy('accept_by')->get(),
            'inKitchen' => StoreOrder::query()->with('connection')->whereIn('store_connection_id', $ids)->where('status', StoreOrderStatus::Accepted->value)->whereNull('sale_id')->orderBy('decided_at')->get(),
            'menu' => MenuItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div wire:poll.10s>
    <x-slot name="header">
        <x-ui.page-header subtitle="Delivery platform orders: accept them into the kitchen, then bill them when the rider picks up">Platform Orders</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-3 lg:col-span-2">
            <h2 class="text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Waiting to accept</h2>
            @forelse ($waiting as $order)
                @php($left = \App\Actions\PlatformOrders::secondsLeft($order))
                <x-ui.card wire:key="waiting-{{ $order->id }}" data-platform-order="{{ $order->id }}">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="font-semibold text-ink">{{ $order->connection?->name }} · {{ $order->external_order_id }}</p>
                            <p class="text-xs text-ink-muted">{{ $order->customer_name }} {{ $order->delivery_address ? '· '.$order->delivery_address : '' }} · {{ $order->isPrepaid() ? 'paid online' : 'cash on delivery' }}</p>
                        </div>
                        <x-ui.badge :variant="$left !== null && $left < 0 ? 'danger' : 'warning'" data-countdown>{{ $left === null ? '' : ($left < 0 ? 'Overdue by '.\Carbon\CarbonInterval::seconds(-$left)->cascade()->forHumans(['short' => true]) : \Carbon\CarbonInterval::seconds($left)->cascade()->forHumans(['short' => true]).' left') }}</x-ui.badge>
                    </div>
                    <ul class="mt-2 space-y-1 text-sm">
                        @foreach ($order->items as $item)
                            <li wire:key="pi-{{ $item->id }}" class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-ink">{{ $item->quantity }} × {{ $item->product_name }} <span class="text-ink-faint">Rs {{ number_format((float) $item->unit_price, 0) }}</span></span>
                                @if ($item->menu_item_id)
                                    <span class="text-xs text-ink-faint">→ {{ $menu->firstWhere('id', $item->menu_item_id)?->name }}</span>
                                @else
                                    <span class="flex gap-1">
                                        <select wire:model="matching.{{ $item->id }}" class="rounded-lg border-line-strong bg-surface text-xs text-ink" aria-label="Menu item">
                                            <option value="">Match to…</option>
                                            @foreach ($menu as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach
                                        </select>
                                        <x-ui.button size="sm" variant="ghost" wire:click="match({{ $item->id }})" data-match="{{ $item->id }}">Match</x-ui.button>
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="mt-3 flex justify-end gap-2">
                        <x-ui.button size="sm" variant="ghost" wire:click="askReject({{ $order->id }})">Reject</x-ui.button>
                        <x-ui.button size="sm" wire:click="accept({{ $order->id }})" data-accept="{{ $order->id }}">Accept to kitchen</x-ui.button>
                    </div>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="Nothing waiting" description="Orders from your connected platforms appear here." />
            @endforelse

            <h2 class="pt-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">In the kitchen</h2>
            @forelse ($inKitchen as $order)
                <x-ui.card wire:key="kitchen-{{ $order->id }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-sm text-ink">{{ $order->connection?->name }} · {{ $order->external_order_id }} <span class="text-xs text-ink-faint">{{ $order->platform_status }}</span>
                            @if ($order->food_order_id)<a href="{{ route('food-orders.show', $order->food_order_id) }}" wire:navigate class="ml-1 text-xs font-semibold text-link">Order</a>@endif</span>
                        <span class="flex gap-1">
                            <x-ui.button size="sm" variant="ghost" wire:click="prepared({{ $order->id }})">Prepared</x-ui.button>
                            <x-ui.button size="sm" wire:click="pickedUp({{ $order->id }})" data-picked-up="{{ $order->id }}">Picked up</x-ui.button>
                        </span>
                    </div>
                </x-ui.card>
            @empty
                <p class="text-sm text-ink-faint">None.</p>
            @endforelse
        </div>

        <x-ui.card data-connections>
            <h2 class="text-base font-bold text-ink">Connections</h2>
            <p class="mt-1 text-xs text-ink-faint">For delivery apps that send orders through the HisabOKitab Channel API (docs: Channel API v1). foodpanda connects once a Delivery Hero partnership is in place; it can't be connected yet. Your own website connects in Settings › Integrations › Online Store, and its orders come to Online Store Orders.</p>
            <ul class="mt-2 divide-y divide-line text-sm">
                @foreach ($connections as $c)
                    <li wire:key="conn-{{ $c->id }}" class="py-2" x-data="{ auto: {{ $c->auto_accept ? 'true' : 'false' }}, minutes: {{ (int) $c->accept_minutes }} }">
                        <span class="font-semibold text-ink">{{ $c->name }}</span> <span class="text-xs text-ink-faint">{{ $c->public_id }}</span>
                        <div class="mt-1 flex flex-wrap items-center gap-2 text-xs">
                            <label class="flex items-center gap-1"><input type="checkbox" x-model="auto" class="rounded border-line-strong text-primary"> Auto-accept</label>
                            <label class="flex items-center gap-1">Accept within <input type="number" min="1" max="60" x-model.number="minutes" class="w-14 rounded border-line-strong text-xs"> min</label>
                            <button type="button" class="font-semibold text-link" x-on:click="$wire.settings({{ $c->id }}, auto, minutes)">Save</button>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($issued)
                <div class="mt-3 rounded-xl border border-warning/20 bg-warning-soft p-3 text-xs text-warning" data-issued>
                    Copy these now; they aren't shown again.<br>Connection: <code>{{ $issued['id'] }}</code><br>API token: <code class="break-all">{{ $issued['token'] }}</code><br>Signing secret: <code class="break-all">{{ $issued['secret'] }}</code>
                </div>
            @endif
            <form wire:submit="connect" class="mt-3 flex gap-2">
                <x-ui.input wire:model="connectionName" aria-label="Connection name" placeholder="Delivery app" />
                <x-ui.button type="submit" variant="secondary" data-connect>Connect</x-ui.button>
            </form>
        </x-ui.card>
    </div>

    <x-ui.modal name="platform-reject" max-width="sm">
        <form wire:submit="reject" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Reject this order</h2>
            <x-ui.field label="Why" name="rejectReason" for="rejectReason"><x-ui.input wire:model="rejectReason" id="rejectReason" placeholder="Item finished" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'platform-reject' })">Cancel</x-ui.button><x-ui.button type="submit" variant="danger">Reject</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
