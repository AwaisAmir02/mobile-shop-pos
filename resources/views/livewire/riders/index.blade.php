<?php

use App\Actions\RiderDeliveries;
use App\Enums\CourierKey;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\ShipmentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\Sale;
use App\Models\Shipment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Riders (Food group P1): delivery bills waiting for a rider, what each
 * rider has out, and handing in the cash they collected (RiderDeliveries,
 * the courier cash-on-delivery path with the shop's own staff as courier).
 */
new #[Layout('layouts.app')] #[Title('Riders')] class extends Component
{
    use Toasts;

    /** @var array<int|string, string> sale id => rider id */
    public array $assign = [];

    /** @var array<int|string, list<string>> rider id => ticked delivery ids */
    public array $handIn = [];

    public function dispatchRider(int $saleId): void
    {
        try {
            RiderDeliveries::dispatch(Sale::findOrFail($saleId), (int) ($this->assign[$saleId] ?? 0), Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Out for delivery.');
    }

    public function delivered(int $shipmentId): void
    {
        RiderDeliveries::delivered(Shipment::findOrFail($shipmentId));
        $this->toastSuccess('Delivered. Hand in the cash when the rider is back.');
    }

    public function cameBack(int $shipmentId): void
    {
        RiderDeliveries::returned(Shipment::findOrFail($shipmentId));
        $this->toastSuccess('Back at the shop. Deliver it again or cancel the bill from Sales.');
    }

    public function settle(int $riderId): void
    {
        try {
            $settlement = RiderDeliveries::settle(Auth::user()->shop, $riderId, array_map('intval', $this->handIn[$riderId] ?? []), Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        unset($this->handIn[$riderId]);
        $this->toastSuccess('Rs '.number_format((float) $settlement->net_amount, 2).' handed in, into cash.');
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;
        $out = Shipment::query()->with('sale')->where('courier', CourierKey::OwnRider->value)->whereIn('status', [ShipmentStatus::OutForDelivery->value])->orderBy('booked_at')->get();
        $cash = RiderDeliveries::cashWith($shopId);

        return [
            'waiting' => Sale::query()->with('delivery')
                ->where('source', SaleSource::FoodOrder->value)->where('status', '!=', SaleStatus::Cancelled->value)
                ->whereHas('delivery')
                ->whereDoesntHave('shipments', fn ($q) => $q->where('status', '!=', ShipmentStatus::Cancelled->value))
                ->whereDate('created_at', '>=', now()->subDays(2)->toDateString())
                ->orderBy('id')->get(),
            'out' => $out,
            'cash' => $cash->groupBy('rider_id'),
            'riders' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])->keyBy('id'),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Delivery bills, who has them, and the cash they bring back">Riders</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-3">
        <section data-waiting>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Waiting for a rider</h2>
            @forelse ($waiting as $sale)
                <x-ui.card wire:key="waiting-{{ $sale->id }}" class="mb-2">
                    <p class="text-sm font-semibold text-ink">{{ $sale->invoiceNumber() }} · Rs {{ number_format($sale->amountDue(), 0) }} to collect</p>
                    <p class="text-xs text-ink-muted">{{ $sale->delivery?->name }} · {{ $sale->delivery?->phone }}</p>
                    <p class="text-xs text-ink-faint">{{ $sale->delivery?->address }}</p>
                    <div class="mt-2 flex gap-2">
                        <select wire:model="assign.{{ $sale->id }}" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Rider">
                            <option value="">Rider…</option>
                            @foreach ($riders as $rider)
                                <option value="{{ $rider->id }}">{{ $rider->name }}</option>
                            @endforeach
                        </select>
                        <x-ui.button size="sm" wire:click="dispatchRider({{ $sale->id }})" data-dispatch="{{ $sale->id }}">Send</x-ui.button>
                    </div>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="Nothing waiting" description="Bill a delivery order and it waits here for a rider." />
            @endforelse
        </section>

        <section data-out>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Out now</h2>
            @forelse ($out as $shipment)
                <x-ui.card wire:key="out-{{ $shipment->id }}" class="mb-2">
                    <p class="text-sm font-semibold text-ink">{{ $shipment->reference }} · {{ $shipment->courier_name }}</p>
                    <p class="text-xs text-ink-muted">Rs {{ number_format((float) $shipment->cod_amount, 0) }} to collect · {{ $shipment->consignee_name }}</p>
                    <div class="mt-2 flex gap-2">
                        <x-ui.button size="sm" wire:click="delivered({{ $shipment->id }})" data-delivered="{{ $shipment->id }}">Delivered</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" wire:click="cameBack({{ $shipment->id }})">Came back</x-ui.button>
                    </div>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="No rider is out" />
            @endforelse
        </section>

        <section data-cash>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Cash with riders</h2>
            @forelse ($cash as $riderId => $deliveries)
                <x-ui.card wire:key="cash-{{ $riderId }}" class="mb-2">
                    <p class="text-sm font-semibold text-ink">{{ $riders->get($riderId)?->name ?? 'Rider' }} · Rs {{ number_format($deliveries->sum(fn ($s) => min((float) $s->cod_amount, $s->sale?->amountDue() ?? 0)), 0) }}</p>
                    <div class="mt-2 space-y-1">
                        @foreach ($deliveries as $shipment)
                            <x-ui.checkbox wire:key="hand-{{ $shipment->id }}" wire:model="handIn.{{ $riderId }}" value="{{ $shipment->id }}" :label="$shipment->reference.' · Rs '.number_format((float) $shipment->cod_amount, 0)" />
                        @endforeach
                    </div>
                    <div class="mt-2 text-right"><x-ui.button size="sm" wire:click="settle({{ $riderId }})" data-settle="{{ $riderId }}">Hand in ticked</x-ui.button></div>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="No cash out" description="Delivered bills wait here until the rider hands the cash in." />
            @endforelse
        </section>
    </div>
</div>
