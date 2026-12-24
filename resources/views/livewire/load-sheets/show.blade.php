<?php

use App\Actions\LoadSheets;
use App\Livewire\Concerns\Toasts;
use App\Models\LoadSheet;
use App\Models\SalesOrder;
use App\Services\LoadSheetPdfService;
use App\Support\BranchContext;
use App\Support\Quantity;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One van run (W7): what to load (each product totalled), the stops in route
 * order with what each customer owes, and the settlement at the end of the
 * day: every order delivered or brought back. Van stock, when the load is
 * recorded: loaded, delivered, what should be on the van, and the count of
 * what came back at settlement (LoadSheets::vanStock).
 */
new #[Layout('layouts.app')] #[Title('Load Sheet')] class extends Component
{
    use Toasts;

    public LoadSheet $sheet;

    /** @var array<int, string> product id => quantity loaded, while recording the load */
    public array $loaded = [];

    public bool $recordingLoad = false;

    /** @var array<int, string> product id => quantity counted back, for settlement */
    public array $returned = [];

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(LoadSheet $sheet): void
    {
        $this->sheet = $sheet;
        $this->prefillReturns();
    }

    public function startLoad(): void
    {
        $recorded = $this->sheet->items()->pluck('loaded', 'product_id');
        $this->loaded = $recorded->isNotEmpty()
            ? $recorded->map(fn ($quantity) => (string) Quantity::normalize($quantity))->all()
            : collect(LoadSheets::loadingList($this->sheet))->mapWithKeys(fn (array $row) => [$row['product_id'] => (string) $row['quantity']])->all();
        $this->resetErrorBag();
        $this->recordingLoad = true;
    }

    public function saveLoad(): void
    {
        $this->resetErrorBag();
        LoadSheets::recordLoad($this->sheet, $this->loaded);
        $this->recordingLoad = false;
        $this->prefillReturns();
        $this->toastSuccess('Van load saved.');
    }

    /** What should come back, unless already counted, as the starting count. */
    protected function prefillReturns(): void
    {
        $this->returned = collect(LoadSheets::vanStock($this->sheet))
            ->mapWithKeys(fn (array $row) => [$row['product_id'] => (string) ($row['returned'] ?? max(0, $row['on_van']))])
            ->all();
    }

    public function bringBack(int $orderId): void
    {
        LoadSheets::bringBack(SalesOrder::where('load_sheet_id', $this->sheet->id)->findOrFail($orderId));
        $this->toastSuccess('Taken off the van. It stays booked.');
    }

    public function settle(): void
    {
        $this->resetErrorBag();
        LoadSheets::settle($this->sheet, $this->returned);
        $this->sheet = $this->sheet->fresh();
        $this->toastSuccess('Load sheet settled.');
    }

    public function pdf(): StreamedResponse
    {
        return app(LoadSheetPdfService::class)->download($this->sheet);
    }

    public function with(): array
    {
        $stops = LoadSheets::stops($this->sheet);

        return [
            'loading' => LoadSheets::loadingList($this->sheet),
            'vanStock' => LoadSheets::vanStock($this->sheet),
            'stops' => $stops,
            'collected' => round((float) $stops->filter(fn ($o) => $o->sale)->sum(fn ($o) => $o->sale->amountPaid()), 2),
            'deliveredValue' => round((float) $stops->filter(fn ($o) => $o->sale)->sum(fn ($o) => (float) $o->sale->total), 2),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('load-sheets.index') }}" back-label="Load Sheets" :subtitle="collect([$sheet->load_date->format('d M Y'), $sheet->deliveryRoute?->name, $sheet->vehicle, $sheet->driver, $sheet->salesman?->name])->filter()->implode(' · ')">{{ $sheet->number() }}</x-ui.page-header>
    </x-slot>

    <x-ui.stat-row>
        <x-ui.stat label="Stops" :value="$stops->count()" :sub="$stops->where('status', \App\Enums\SalesOrderStatus::Booked)->count().' still to deliver'" />
        <x-ui.stat label="Delivered" value="Rs {{ number_format($deliveredValue, 2) }}" />
        <x-ui.stat label="Collected" value="Rs {{ number_format($collected, 2) }}" sub="Cash and account, on delivery" />
    </x-ui.stat-row>

    <div class="mb-4 flex flex-wrap justify-end gap-2">
        <x-ui.button variant="secondary" wire:click="pdf" data-load-sheet-pdf>Print Load Sheet</x-ui.button>
        @if ($sheet->isOpen())
            <x-ui.button wire:click="settle" data-settle-sheet>Settle</x-ui.button>
        @endif
    </div>
    @error('settle')<p class="mb-4 text-sm text-danger">{{ $message }}</p>@enderror

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Load" description="Undelivered orders, product by product" data-loading-list>
            @if ($loading === [])
                <p class="text-sm text-ink-faint">Nothing left to deliver.</p>
            @else
                <ul class="divide-y divide-line text-sm">
                    @foreach ($loading as $row)
                        <li class="flex justify-between gap-3 py-2">
                            <span class="text-ink">{{ $row['product'] }}</span>
                            <span class="font-semibold tabular-nums text-ink">
                                {{ \App\Support\Quantity::grouped($row['quantity']) }}
                                @if ($row['pack_size'] > 1 && $row['pack_name'])
                                    <span class="block text-xs font-normal text-ink-faint">{{ intdiv((int) $row['quantity'], (int) $row['pack_size']) }} {{ mb_strtolower($row['pack_name']) }} + {{ (int) $row['quantity'] % (int) $row['pack_size'] }}</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-ui.card>

        <x-ui.card title="Stops" description="In route order" class="lg:col-span-2" :padding="false" data-stops>
            <ul class="divide-y divide-line">
                @foreach ($stops as $i => $order)
                    <li wire:key="stop-{{ $order->id }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
                        <div class="min-w-0 text-sm">
                            <p class="font-semibold text-ink">{{ $i + 1 }}. {{ $order->customer?->displayName() }}</p>
                            <p class="text-xs text-ink-faint">{{ collect([$order->customer?->area, $order->customer?->phone, $order->number(), 'Rs '.number_format($order->estimated_total, 0)])->filter()->implode(' · ') }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            @if ($order->status === \App\Enums\SalesOrderStatus::Delivered)
                                <x-ui.badge variant="success">Delivered</x-ui.badge>
                                @if ($order->sale)
                                    <a href="{{ route('sales.show', $order->sale) }}" wire:navigate class="text-xs text-link hover:underline">{{ $order->sale->invoiceNumber() }}</a>
                                @endif
                            @elseif ($order->isOpen())
                                <x-ui.button size="sm" href="{{ route('sales-orders.show', $order) }}" wire:navigate>Deliver</x-ui.button>
                                <x-ui.button size="sm" variant="secondary" wire:click="bringBack({{ $order->id }})">Not delivered</x-ui.button>
                            @else
                                <x-ui.badge>{{ $order->statusLabel() }}</x-ui.badge>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    </div>

    <x-ui.card title="Van stock" description="What went out on the van, what was delivered, and what should come back" class="mt-6" data-van-stock>
        @if ($recordingLoad)
            <form wire:submit="saveLoad" class="space-y-3">
                <p class="text-sm text-ink-muted">What was loaded, product by product. It starts at the loading list; change it if the van took more or less.</p>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($loaded as $productId => $quantity)
                        <x-ui.field :label="collect($loading)->firstWhere('product_id', $productId)['product'] ?? $sheet->items->firstWhere('product_id', $productId)?->product_name ?? 'Product'"
                            name="loaded.{{ $productId }}" for="loaded{{ $productId }}" wire:key="loaded-{{ $productId }}">
                            <x-ui.input wire:model="loaded.{{ $productId }}" id="loaded{{ $productId }}" inputmode="decimal" />
                        </x-ui.field>
                    @endforeach
                </div>
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" wire:click="$set('recordingLoad', false)">Cancel</x-ui.button>
                    <x-ui.button type="submit" data-save-load>Save load</x-ui.button>
                </div>
            </form>
        @elseif ($vanStock === [])
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-ink-faint">Record what the van was loaded with to check what comes back against it.</p>
                @if ($sheet->isOpen() && $loading !== [])
                    <x-ui.button variant="secondary" wire:click="startLoad" data-record-load>Record load</x-ui.button>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs uppercase tracking-wide text-ink-faint">
                            <th class="py-2 pr-3">Product</th>
                            <th class="py-2 pr-3 text-right">Loaded</th>
                            <th class="py-2 pr-3 text-right">Delivered</th>
                            <th class="py-2 pr-3 text-right">On the van</th>
                            <th class="py-2 pr-3 text-right">Came back</th>
                            <th class="py-2 text-right">Short / over</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($vanStock as $row)
                            <tr wire:key="van-{{ $row['product_id'] }}" data-van-row="{{ $row['product_id'] }}">
                                <td class="py-2 pr-3 text-ink">{{ $row['product'] }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $row['loaded'] }}</td>
                                <td class="py-2 pr-3 text-right tabular-nums">{{ $row['delivered'] }}</td>
                                <td class="py-2 pr-3 text-right font-semibold tabular-nums text-ink">{{ $row['on_van'] }}</td>
                                <td class="py-2 pr-3 text-right">
                                    @if ($sheet->isOpen())
                                        <input type="text" inputmode="decimal" wire:model="returned.{{ $row['product_id'] }}" aria-label="Came back: {{ $row['product'] }}"
                                            class="w-20 rounded-lg border-line-strong bg-surface py-1 text-right text-sm text-ink focus:border-link focus:ring-link" />
                                        @error('returned.'.$row['product_id'])<span class="block text-xs text-danger">{{ $message }}</span>@enderror
                                    @else
                                        <span class="tabular-nums">{{ $row['returned'] ?? '—' }}</span>
                                    @endif
                                </td>
                                <td @class([
                                    'py-2 text-right font-semibold tabular-nums',
                                    'text-danger' => ($row['difference'] ?? 0) < 0,
                                    'text-success' => ($row['difference'] ?? 0) > 0,
                                    'text-ink-faint' => ! $row['difference'],
                                ])>
                                    {{ $row['difference'] === null ? '—' : ($row['difference'] > 0 ? '+'.$row['difference'] : $row['difference']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($sheet->isOpen())
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-ink-faint">Count what comes back before you settle; settling saves the count.</p>
                    <x-ui.button size="sm" variant="ghost" wire:click="startLoad">Change load</x-ui.button>
                </div>
            @endif
        @endif
    </x-ui.card>
</div>
