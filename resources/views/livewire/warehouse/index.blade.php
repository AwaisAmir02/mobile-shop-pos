<?php

use App\Actions\Bins;
use App\Livewire\Concerns\Toasts;
use App\Models\BinStock;
use App\Models\Branch;
use App\Models\StockLocation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** The bins of the branch being worked in, and what is in each. */
new #[Layout('layouts.app')] #[Title('Warehouse')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $code = '';
    public string $name = '';

    public function openForm(?int $id = null): void
    {
        $location = $id !== null ? StockLocation::findOrFail($id) : null;
        $this->editingId = $location?->id;
        $this->code = (string) $location?->code;
        $this->name = (string) $location?->name;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bin-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $shopId = Auth::user()->shop_id;
        $location = $this->editingId !== null ? StockLocation::findOrFail($this->editingId) : null;
        Bins::saveLocation($shopId, Bins::workingBranchId($shopId), $location, $this->code, $this->name);
        $this->dispatch('close-modal', name: 'bin-form');
        $this->toastSuccess($location ? 'Bin saved.' : 'Bin added.');
    }

    public function archive(int $id): void
    {
        try {
            Bins::archive(StockLocation::findOrFail($id));
            $this->toastSuccess('Bin archived.');
        } catch (ValidationException $e) {
            $this->toastError($e->validator->errors()->first());
        }
    }

    public function with(): array
    {
        $branchId = Bins::workingBranchId(Auth::user()->shop_id);
        $bins = StockLocation::query()->active()->where('branch_id', $branchId)->orderBy('code')
            ->withCount('stocks')->get();

        return [
            'bins' => $bins,
            'branch' => Branch::find($branchId),
            'products' => BinStock::query()->whereIn('stock_location_id', $bins->modelKeys())->distinct()->count('product_id'),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Where stock sits at {{ $branch?->name }}">Warehouse</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="warehouse" label="Warehouse sections" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-ink-muted">{{ $bins->count() }} {{ $bins->count() === 1 ? 'bin' : 'bins' }}, {{ $products }} {{ $products === 1 ? 'product' : 'products' }} in them. Stock not put in a bin is under No bin and sells first.</p>
        <x-ui.button wire:click="openForm" data-new-bin>New Bin</x-ui.button>
    </div>

    @if ($bins->isEmpty())
        <x-ui.empty-state title="No bins yet" description="Add the racks, shelves or bins you keep stock in, like A-01, then put stock away into them." />
    @else
        <x-ui.table stack :headers="['Bin', 'Products', '']" data-bins>
            @foreach ($bins as $bin)
                <tr wire:key="bin-{{ $bin->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">
                        <a href="{{ route('warehouse.bin', $bin) }}" wire:navigate class="text-link hover:underline">{{ $bin->code }}</a>
                        @if ($bin->name)<span class="block text-xs font-normal text-ink-faint">{{ $bin->name }}</span>@endif
                    </td>
                    <td data-label="Products" class="px-4 py-2.5 text-sm text-ink-muted">{{ $bin->stocks_count ?: 'Empty' }}</td>
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                        <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $bin->id }})">Edit</x-ui.button>
                        @if ($bin->stocks_count === 0)
                            <x-ui.button size="sm" variant="ghost" wire:click="archive({{ $bin->id }})" confirm="Archive {{ $bin->code }}?">Archive</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="bin-form" max-width="md">
        <form wire:submit="save" class="space-y-4 p-6" data-bin-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit bin' : 'New bin' }}</h2>
            <x-ui.field label="Code" name="code" for="binCode" help="Short and on the label, like A-01"><x-ui.input wire:model="code" id="binCode" maxlength="30" /></x-ui.field>
            <x-ui.field label="Name" name="name" for="binName" help="Optional, like Raw steel rack"><x-ui.input wire:model="name" id="binName" maxlength="80" /></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bin-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
