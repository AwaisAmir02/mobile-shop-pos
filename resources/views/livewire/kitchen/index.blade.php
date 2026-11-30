<?php

use App\Actions\FoodOrders;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Models\FoodOrderItem;
use App\Models\KitchenStation;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Kitchen display (Food group P1): what each station has to cook, ticket by
 * ticket, oldest first, refreshing every few seconds. Works in any browser,
 * so a cheap Android tablet or a TV on the kitchen wall can show it. A cook
 * taps an item (or the whole ticket) when it is ready; the waiter sees it on
 * the order. Nothing here moves stock or money.
 */
new #[Layout('layouts.app')] #[Title('Kitchen')] class extends Component
{
    #[Url(as: 'station', except: '')]
    public string $station = '';

    public function ready(int $lineId): void
    {
        FoodOrders::markReady(FoodOrderItem::findOrFail($lineId));
    }

    public function ticketReady(int $orderId, int $kot): void
    {
        foreach ($this->pending()->where('food_order_id', $orderId)->where('kot_number', $kot) as $line) {
            FoodOrders::markReady($line);
        }
    }

    protected function pending(): \Illuminate\Support\Collection
    {
        return FoodOrderItem::query()
            ->with(['order.diningTable', 'station'])
            ->where('status', FoodItemStatus::Sent->value)
            ->whereHas('order', fn ($q) => $q->where('status', '!=', FoodOrderStatus::Cancelled->value))
            ->when($this->station !== '', fn ($q) => $this->station === 'none' ? $q->whereNull('kitchen_station_id') : $q->where('kitchen_station_id', (int) $this->station))
            ->orderBy('sent_at')->orderBy('id')
            ->get();
    }

    public function with(): array
    {
        return [
            'stations' => KitchenStation::query()->orderBy('sort_order')->orderBy('name')->get(),
            'tickets' => $this->pending()->groupBy(fn (FoodOrderItem $line) => $line->food_order_id.'-'.$line->kot_number),
        ];
    }
}; ?>

<div wire:poll.5s>
    <x-slot name="header">
        <x-ui.page-header subtitle="What to cook now, oldest ticket first">Kitchen</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap gap-1.5" data-stations>
        <button type="button" wire:click="$set('station', '')" @class(['rounded-full px-3 py-1 text-sm font-semibold', 'bg-primary text-on-primary' => $station === '', 'bg-surface-sunken text-ink-muted' => $station !== ''])>All stations</button>
        @foreach ($stations as $s)
            <button type="button" wire:key="station-{{ $s->id }}" wire:click="$set('station', '{{ $s->id }}')" @class(['rounded-full px-3 py-1 text-sm font-semibold', 'bg-primary text-on-primary' => $station === (string) $s->id, 'bg-surface-sunken text-ink-muted' => $station !== (string) $s->id])>{{ $s->name }}</button>
        @endforeach
    </div>

    @if ($tickets->isEmpty())
        <x-ui.empty-state title="Nothing to cook" description="Tickets appear here as soon as an order is sent to the kitchen." />
    @else
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4" data-tickets>
            @foreach ($tickets as $key => $lines)
                @php($first = $lines->first())
                <x-ui.card wire:key="ticket-{{ $key }}" data-ticket="{{ $key }}">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="text-lg font-extrabold text-ink">{{ $first->order->label() }}</p>
                            <p class="text-xs text-ink-faint">Ticket {{ $first->kot_number }} · {{ $first->order->order_type->label() }} · {{ $first->sent_at?->diffForHumans(short: true) }}</p>
                        </div>
                        <x-ui.button size="sm" wire:click="ticketReady({{ $first->food_order_id }}, {{ $first->kot_number }})" data-ticket-ready="{{ $key }}">All ready</x-ui.button>
                    </div>
                    <ul class="mt-3 space-y-2">
                        @foreach ($lines as $line)
                            <li wire:key="kds-{{ $line->id }}" class="flex items-start justify-between gap-2 text-sm">
                                <span>
                                    <span class="text-base font-bold text-ink">{{ \App\Support\Quantity::plain($line->quantity) }} × {{ $line->name }}</span>
                                    @if ($line->modifiers)
                                        <span class="block text-ink-muted">{{ $line->modifierText() }}</span>
                                    @endif
                                    @if ($line->note)
                                        <span class="block font-semibold text-warning">{{ $line->note }}</span>
                                    @endif
                                    @if ($station === '' && $line->station)
                                        <span class="block text-xs text-ink-faint">{{ $line->station->name }}</span>
                                    @endif
                                </span>
                                <button type="button" wire:click="ready({{ $line->id }})" class="rounded-full border border-line px-2 py-0.5 text-xs font-semibold text-link" data-ready="{{ $line->id }}">Ready</button>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endforeach
        </div>
    @endif
</div>
