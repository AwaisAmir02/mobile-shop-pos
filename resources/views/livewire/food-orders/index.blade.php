<?php

use App\Actions\FoodOrders;
use App\Enums\FoodOrderStatus;
use App\Enums\FoodOrderType;
use App\Livewire\Concerns\Toasts;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\FoodOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Food Orders (Food group P1): the floor and the counter. Tables with what
 * sits at each (dine-in shops only, Shop::servesDineIn), the open takeaway
 * and delivery orders with their token numbers, and New Order. An order is
 * filled and billed on its own page (food-orders.show).
 */
new #[Layout('layouts.app')] #[Title('Food Orders')] class extends Component
{
    use Toasts;

    public string $orderType = '';
    public string $tableId = '';
    public string $waiterId = '';
    public string $guests = '';

    public function mount(): void
    {
        $this->orderType = FoodOrderType::offeredBy(Auth::user()->shop)[0]->value;
    }

    public function startOrder(string $type, ?int $tableId = null): void
    {
        $this->orderType = $type;
        $this->tableId = $tableId ? (string) $tableId : '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'new-order');
    }

    public function openOrder(): void
    {
        try {
            $order = FoodOrders::open(Auth::user()->shop, [
                'order_type' => $this->orderType,
                'dining_table_id' => $this->tableId,
                'waiter_id' => $this->waiterId,
                'guests' => $this->guests,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->redirectRoute('food-orders.show', $order, navigate: true);
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $open = FoodOrder::query()->with(['diningTable', 'waiter', 'items'])->where('status', FoodOrderStatus::Open->value)->orderBy('id')->get();

        return [
            'dineIn' => $shop->servesDineIn(),
            'types' => FoodOrderType::offeredBy($shop),
            'tables' => $shop->servesDineIn() ? DiningTable::query()->where('is_active', true)->orderBy('area')->orderBy('sort_order')->orderBy('name')->get() : collect(),
            'atTable' => $open->whereNotNull('dining_table_id')->keyBy('dining_table_id'),
            'counter' => $open->whereNull('dining_table_id')->values(),
            'staff' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            // P2: bookings due soon, shown on their table.
            'booked' => $shop->usesTool(\App\Enums\FoodTool::Reservations) ? \App\Actions\TableReservations::upcoming($shop->id) : collect(),
            'billedToday' => FoodOrder::query()->where('status', FoodOrderStatus::Billed->value)->whereDate('order_date', \App\Support\BatchExpiry::today())->count(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Tables, counter orders and deliveries that are still open">Food Orders</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        @foreach ($types as $type)
            <x-ui.button :variant="$loop->first ? 'primary' : 'secondary'" wire:click="startOrder('{{ $type->value }}')" data-new-order="{{ $type->value }}">New {{ $type->label() }}</x-ui.button>
        @endforeach
    </div>

    @if ($dineIn)
        <section class="mb-6" data-floor>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Tables</h2>
            @if ($tables->isEmpty())
                <x-ui.empty-state title="No tables yet" description="Add your tables on Food Setup, or switch dine-in off there if you only serve at the counter." />
            @else
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-6">
                    @foreach ($tables as $table)
                        @php($order = $atTable->get($table->id))
                        <div wire:key="table-{{ $table->id }}">
                            @if ($order)
                                <a href="{{ route('food-orders.show', $order) }}" wire:navigate data-table="{{ $table->id }}" data-taken class="block rounded-2xl border border-primary/30 bg-primary-soft px-4 py-3 text-on-primary-soft shadow-soft">
                                    <span class="block text-base font-bold">{{ $table->name }}</span>
                                    <span class="block text-xs">#{{ $order->number }} · Rs {{ number_format($order->itemsTotal(), 0) }}</span>
                                    <span class="block text-xs">{{ $order->waiter?->name ?? 'No waiter' }}{{ $order->unsentCount() > 0 ? ' · '.$order->unsentCount().' not sent' : '' }}</span>
                                    @if ($order->pendingCount() > 0)
                                        <span class="mt-1 block text-xs font-bold" data-guest-waiting>{{ $order->pendingCount() }} from the table QR to approve</span>
                                    @endif
                                </a>
                            @else
                                <button type="button" wire:click="startOrder('dine_in', {{ $table->id }})" data-table="{{ $table->id }}" class="block w-full rounded-2xl border border-line bg-surface px-4 py-3 text-left shadow-soft hover:border-line-strong">
                                    <span class="block text-base font-bold text-ink">{{ $table->name }}</span>
                                    <span class="block text-xs text-ink-faint">{{ $table->area ?: 'Free' }}{{ $table->seats ? ' · '.$table->seats.' seats' : '' }}</span>
                                    @if ($booked->has($table->id))
                                        <span class="mt-1 block text-xs font-semibold text-warning" data-booked="{{ $table->id }}">Booked {{ $booked->get($table->id)->starts_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('g:i a') }} · {{ $booked->get($table->id)->name }} ({{ $booked->get($table->id)->party_size }})</span>
                                    @endif
                                </button>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <section data-counter-orders>
        <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ $dineIn ? 'Takeaway & delivery' : 'Open orders' }}</h2>
        @if ($counter->isEmpty())
            <x-ui.empty-state title="Nothing open" description="{{ $billedToday }} {{ str('order')->plural($billedToday) }} billed today." />
        @else
            <x-ui.table :headers="['Token', 'Type', 'Items', 'Total', '']">
                @foreach ($counter as $order)
                    <tr wire:key="order-{{ $order->id }}">
                        <td class="px-4 py-2.5 text-sm font-bold text-ink">#{{ $order->number }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->order_type->label() }}{{ $order->delivery_name ? ' · '.$order->delivery_name : '' }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->items->filter(fn ($i) => $i->status->isBillable())->count() }}{{ $order->unsentCount() > 0 ? ' ('.$order->unsentCount().' not sent)' : '' }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($order->itemsTotal(), 0) }}</td>
                        <td class="px-4 py-2.5 text-right text-sm"><a href="{{ route('food-orders.show', $order) }}" wire:navigate class="font-semibold text-link hover:underline">Open</a></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </section>

    <x-ui.modal name="new-order" max-width="md">
        <form wire:submit="openOrder" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">New order</h2>
            <x-ui.segmented name="orderType" wire:model.live="orderType" :options="collect($types)->mapWithKeys(fn ($t) => [$t->value => $t->label()])->all()" label="Order type" />
            <x-ui.error :messages="$errors->get('orderType')" />
            @if ($orderType === 'dine_in')
                <x-ui.field label="Table" name="tableId" for="newOrderTable">
                    <select wire:model="tableId" id="newOrderTable" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($tables as $table)
                            <option value="{{ $table->id }}" @disabled($atTable->has($table->id))>{{ $table->name }}{{ $atTable->has($table->id) ? ' (taken)' : '' }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Guests" name="guests" for="newOrderGuests" help="Optional"><x-ui.input wire:model="guests" id="newOrderGuests" type="number" min="1" max="99" /></x-ui.field>
            @endif
            <x-ui.field label="Taken by" name="waiterId" for="newOrderWaiter" help="Tips on this order go to them.">
                <select wire:model="waiterId" id="newOrderWaiter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Nobody chosen</option>
                    @foreach ($staff as $person)
                        <option value="{{ $person->id }}">{{ $person->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'new-order' })">Cancel</x-ui.button><x-ui.button type="submit">Start order</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
