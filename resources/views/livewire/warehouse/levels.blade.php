<?php

use App\Actions\BranchLevels;
use App\Livewire\Concerns\Toasts;
use App\Models\Branch;
use App\Models\BranchReorderLevel;
use App\Models\Product;
use App\Support\BranchContext;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Restock levels per branch, and the branches due a top-up from Main. */
new #[Layout('layouts.app')] #[Title('Branch Levels')] class extends Component
{
    use Toasts;

    public string $branchId = '';
    public string $productId = '';
    public string $level = '';
    public string $upTo = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->shop->branch_stock_enabled, 404);
    }

    public function edit(int $id): void
    {
        $row = BranchReorderLevel::findOrFail($id);
        $this->branchId = (string) $row->branch_id;
        $this->productId = (string) $row->product_id;
        $this->level = Quantity::plain($row->level);
        $this->upTo = $row->up_to === null ? '' : Quantity::plain($row->up_to);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $branch = Branch::query()->whereNull('archived_at')->findOrFail((int) $this->branchId);
        BranchLevels::save(Product::findOrFail((int) $this->productId), $branch->id, $this->level, $this->upTo);
        $this->reset('productId', 'level', 'upTo');
        $this->toastSuccess('Saved.');
    }

    public function remove(int $id): void
    {
        BranchReorderLevel::findOrFail($id)->delete();
        $this->toastSuccess('Removed.');
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;

        return [
            'due' => BranchLevels::due($shopId, BranchContext::current()->mainBranchIdFor($shopId)),
            'levels' => BranchReorderLevel::query()->with(['product', 'branch'])->get()->sortBy(fn ($row) => [$row->branch?->name, $row->product?->name])->values(),
            'branches' => Branch::query()->whereNull('archived_at')->ordered()->get(['id', 'name']),
            'products' => Product::query()->whereNull('archived_at')->where('type', '!=', 'sim')->orderBy('name')->limit(1000)->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="When a branch runs low, how much to send it">Branch Levels</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="warehouse" label="Warehouse sections" />

    @if ($due !== [])
        <x-ui.card title="Due a top-up" class="mb-6" data-levels-due>
            <ul class="divide-y divide-line text-sm">
                @foreach ($due as $row)
                    @php($unit = $row['level']->product->unit)
                    <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="due-{{ $row['level']->id }}">
                        <span class="text-ink">{{ $row['level']->branch?->name }}: {{ $row['level']->product->name }}, {{ $unit->amount($row['held']) }} left</span>
                        <span class="font-semibold text-ink">Send {{ $unit->amount($row['send']) }}@if ($row['level']->branch && ! $row['level']->branch->is_main)<span class="font-normal text-ink-faint"> · Main has {{ $unit->amount($row['atMain']) }}</span>@endif</span>
                    </li>
                @endforeach
            </ul>
            <p class="border-t border-line px-4 py-3 text-xs text-ink-faint">Send it with a stock transfer. Nothing moves from this list.</p>
        </x-ui.card>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            @if ($levels->isEmpty())
                <x-ui.empty-state title="No levels yet" description="Set the level a branch should restock a product at, and what to top it up to." />
            @else
                <x-ui.table stack :headers="['Branch', 'Product', 'Level', 'Top up to', '']" data-levels>
                    @foreach ($levels as $row)
                        <tr wire:key="level-{{ $row->id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">{{ $row->branch?->name }}</td>
                            <td data-label="Product" class="px-4 py-2.5 text-sm text-ink">{{ $row->product?->name }}</td>
                            <td data-label="Level" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row->product?->unit->amount($row->level) }}</td>
                            <td data-label="Top up to" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row->up_to === null ? 'Twice the level' : $row->product?->unit->amount($row->up_to) }}</td>
                            <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                                <x-ui.button size="sm" variant="ghost" wire:click="edit({{ $row->id }})">Edit</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="remove({{ $row->id }})" confirm="Remove this level?">Remove</x-ui.button>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Set a level">
            <form wire:submit="save" class="space-y-3 p-4" data-level-form>
                <x-ui.field label="Branch" name="branchId" for="levelBranch">
                    <select wire:model="branchId" id="levelBranch" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <div wire:key="level-product-{{ $productId === '' ? 'new' : $productId }}">
                    <x-ui.field label="Product" name="productId" for="levelProduct">
                        <x-ui.select wire:model="productId" id="levelProduct">
                            <option value="">Choose…</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                </div>
                <x-ui.field label="Level" name="level" for="levelAt" help="Listed at or below this. Blank removes it."><x-ui.input wire:model="level" id="levelAt" type="number" min="0" step="any" /></x-ui.field>
                <x-ui.field label="Top up to" name="upTo" for="levelUpTo" help="Optional. Blank is twice the level."><x-ui.input wire:model="upTo" id="levelUpTo" type="number" min="0" step="any" /></x-ui.field>
                <x-ui.button type="submit">Save</x-ui.button>
            </form>
        </x-ui.card>
    </div>
</div>
