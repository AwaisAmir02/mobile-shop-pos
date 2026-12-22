<?php

use App\Actions\Bins;
use App\Livewire\Concerns\Toasts;
use App\Models\BinStock;
use App\Models\Product;
use App\Models\StockLocation;
use App\Support\BranchStock;
use App\Support\Quantity;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One bin: what is in it, putting stock away into it, and moving stock out. */
new #[Layout('layouts.app')] #[Title('Bin')] class extends Component
{
    use Toasts;

    #[Locked]
    public StockLocation $location;

    public string $productId = '';
    public string $quantity = '';

    #[Locked]
    public ?int $movingId = null;

    public string $toId = '';
    public string $moveQuantity = '';

    public function mount(StockLocation $location): void
    {
        abort_if($location->archived_at !== null, 404);
        $this->location = $location;
    }

    public function putAway(): void
    {
        $this->resetErrorBag();
        Bins::putAway($this->location, Product::findOrFail((int) $this->productId), $this->quantity);
        $this->reset('productId', 'quantity');
        $this->toastSuccess('Put away.');
    }

    public function openMove(int $productId): void
    {
        $this->movingId = $productId;
        $this->toId = '';
        $this->moveQuantity = Quantity::plain(BinStock::query()->where('stock_location_id', $this->location->id)->where('product_id', $productId)->value('quantity') ?? 0);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bin-move');
    }

    public function move(): void
    {
        $this->resetErrorBag();
        $to = $this->toId !== '' ? StockLocation::query()->active()->findOrFail((int) $this->toId) : null;
        Bins::move($this->location, $to, Product::findOrFail($this->movingId), $this->moveQuantity);
        $this->dispatch('close-modal', name: 'bin-move');
        $this->toastSuccess($to ? 'Moved to '.$to->code.'.' : 'Moved to No bin.');
    }

    /** Products this branch holds some of outside any bin, with how much. */
    protected function unbinned(): Collection
    {
        $shopId = (int) $this->location->shop_id;
        $pool = BranchStock::pool($shopId, (int) $this->location->branch_id);
        $branches = Bins::poolBranchIds($shopId, (int) $this->location->branch_id);
        $products = BranchStock::whereHeld(Product::query(), $pool)->whereNull('archived_at')->orderBy('name')->limit(500)->get();
        $held = BranchStock::heldMap($products, $pool);
        $binned = BinStock::query()->whereIn('product_id', $products->modelKeys())
            ->whereHas('location', fn ($query) => $query->when($branches !== null, fn ($q) => $q->whereIn('branch_id', $branches)))
            ->groupBy('product_id')->selectRaw('product_id, SUM(quantity) as binned')->pluck('binned', 'product_id');

        return $products->map(fn (Product $product) => ['product' => $product, 'free' => Quantity::subtract($held[$product->id], $binned[$product->id] ?? 0)])
            ->filter(fn (array $row) => Quantity::compare($row['free'], 0) > 0)->values();
    }

    public function with(): array
    {
        $branches = Bins::poolBranchIds((int) $this->location->shop_id, (int) $this->location->branch_id);

        return [
            'contents' => BinStock::query()->with('product')->where('stock_location_id', $this->location->id)->get()->sortBy(fn (BinStock $row) => $row->product?->name)->values(),
            'unbinned' => $this->unbinned(),
            'others' => StockLocation::query()->active()->whereKeyNot($this->location->id)
                ->when($branches !== null, fn ($query) => $query->whereIn('branch_id', $branches))->orderBy('code')->get(),
            'moving' => $this->movingId !== null ? Product::find($this->movingId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('warehouse.index') }}" back-label="Warehouse" subtitle="{{ $location->name }}">Bin {{ $location->code }}</x-ui.page-header>
    </x-slot>

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($contents->isEmpty())
                <x-ui.empty-state title="Empty" description="Put stock away into this bin from what is in no bin yet." />
            @else
                <x-ui.table stack :headers="['Product', 'In this bin', '']" data-bin-contents>
                    @foreach ($contents as $row)
                        <tr wire:key="bin-stock-{{ $row->id }}" data-bin-row="{{ $row->product_id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">{{ $row->product?->name }}</td>
                            <td data-label="In this bin" class="px-4 py-2.5 text-sm text-ink">{{ $row->product?->unit->groupedAmount($row->quantity) }}</td>
                            <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                                <x-ui.button size="sm" variant="ghost" wire:click="openMove({{ $row->product_id }})" data-move="{{ $row->product_id }}">Move</x-ui.button>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Put away" description="From stock that is in no bin">
            <form wire:submit="putAway" class="space-y-3 p-4" data-put-away>
                @if ($unbinned->isEmpty())
                    <p class="text-sm text-ink-faint">Everything here is already in a bin.</p>
                @else
                    <x-ui.field label="Product" name="productId" for="putProduct">
                        <x-ui.select wire:model="productId" id="putProduct">
                            <option value="">Choose…</option>
                            @foreach ($unbinned as $row)
                                <option value="{{ $row['product']->id }}">{{ $row['product']->name }} ({{ $row['product']->unit->amount($row['free']) }} in no bin)</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Quantity" name="quantity" for="putQuantity"><x-ui.input wire:model="quantity" id="putQuantity" type="number" min="0" step="any" /></x-ui.field>
                    <x-ui.button type="submit">Put away</x-ui.button>
                @endif
            </form>
        </x-ui.card>
    </div>

    <x-ui.modal name="bin-move" max-width="md">
        <form wire:submit="move" class="space-y-4 p-6" data-move-form>
            <h2 class="text-lg font-bold text-ink">Move {{ $moving?->name }}</h2>
            <x-ui.field label="To" name="toId" for="moveTo">
                <select wire:model="toId" id="moveTo" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">No bin</option>
                    @foreach ($others as $other)
                        <option value="{{ $other->id }}">{{ $other->label() }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Quantity" name="moveQuantity" for="moveQuantity"><x-ui.input wire:model="moveQuantity" id="moveQuantity" type="number" min="0" step="any" /></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bin-move' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Move</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
