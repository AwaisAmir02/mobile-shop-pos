<?php

use App\Actions\StockCounts;
use App\Enums\ShopScreen;
use App\Enums\StockCountStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\StockCount;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** A count sheet: what was found, line by line, then what posting it changes. */
new #[Layout('layouts.app')] #[Title('Stock Count')] class extends Component
{
    use Toasts;

    #[Locked]
    public StockCount $count;

    /** @var array<string, string> line id => counted */
    public array $counted = [];

    public string $search = '';

    public function mount(StockCount $count): void
    {
        $this->count = $count;
        $this->counted = $count->lines()->get()->mapWithKeys(fn ($line) => [(string) $line->id => $line->counted === null ? '' : Quantity::plain($line->counted)])->all();
    }

    public function save(): void
    {
        $this->resetErrorBag();
        StockCounts::record($this->count, $this->counted);
        $this->toastSuccess('Saved.');
    }

    public function post(): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::StockAdjust), 403);
        $this->resetErrorBag();
        StockCounts::record($this->count, $this->counted);
        StockCounts::post($this->count, Auth::id());
        $this->count->refresh();
        $this->toastSuccess('Posted. The stock is now what was counted.');
    }

    public function cancelCount(): void
    {
        StockCounts::cancel($this->count);
        $this->count->refresh();
        $this->toastSuccess('Count cancelled. Nothing changed.');
    }

    public function with(): array
    {
        $open = $this->count->status === StockCountStatus::Open;
        $term = trim($this->search);
        $canPost = Auth::user()->hasAccessTo(ShopScreen::StockAdjust);
        // A blind count hides what the records say from whoever counts; the one who posts still sees the changes.
        $reviews = $open && ($canPost || ! $this->count->blind);

        return [
            'open' => $open,
            'lines' => $this->count->lines()->with(['product', 'location'])
                ->when($term !== '', fn ($query) => $query->whereHas('product', fn ($q) => $q->where('name', 'like', '%'.$term.'%')))
                ->get()->sortBy(fn ($line) => [$line->product?->name, $line->location?->code ?? ''])->values(),
            'showExpected' => ! $open || ! $this->count->blind,
            'changes' => $reviews ? StockCounts::changes($this->count) : [],
            'moved' => $reviews && StockCounts::movedSince($this->count),
            'canPost' => $canPost,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('warehouse.counts') }}" back-label="Stock Counts" subtitle="{{ $count->branch?->name }} · {{ $count->status->label() }}{{ $count->blind ? ' · blind' : '' }}">{{ $count->reference() }}</x-ui.page-header>
    </x-slot>

    @if ($open)
        <div class="mb-4 flex justify-end" data-page-actions>
            <x-ui.button variant="ghost" wire:click="cancelCount" confirm="Cancel {{ $count->reference() }}? Nothing changes.">Cancel count</x-ui.button>
        </div>
    @endif

    @if ($moved)
        <x-ui.alert variant="warning" class="mb-4">Stock has moved since this count started. Posting sets each product to what you counted, so count again anything that moved.</x-ui.alert>
    @endif

    <div class="mb-3 max-w-xs"><x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Find a product" aria-label="Find a product" /></div>

    <form wire:submit="save">
        <x-ui.table stack :headers="array_values(array_filter(['Product', 'Bin', $showExpected ? 'Records say' : null, 'Counted']))" data-count-lines>
            @foreach ($lines as $line)
                <tr wire:key="line-{{ $line->id }}" data-count-line="{{ $line->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm text-ink">{{ $line->product?->name }}</td>
                    <td data-label="Bin" class="px-4 py-2.5 text-sm text-ink-muted">{{ $line->location?->code ?? 'No bin' }}</td>
                    @if ($showExpected)
                        <td data-label="Records say" class="px-4 py-2.5 text-sm text-ink-muted">{{ $line->product?->unit->amount($line->expected) }}</td>
                    @endif
                    <td data-label="Counted" class="px-4 py-2.5 text-sm">
                        @if ($open)
                            <x-ui.input wire:model="counted.{{ $line->id }}" type="number" min="0" step="any" class="w-28" aria-label="Counted" />
                            <x-ui.error :messages="$errors->get('counted.'.$line->id)" />
                        @else
                            {{ $line->counted === null ? 'Not counted' : $line->product?->unit->amount($line->counted) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        @if ($open)
            <div class="mt-3 flex justify-end"><x-ui.button type="submit" variant="secondary">Save counts</x-ui.button></div>
        @endif
    </form>

    @if ($open && $changes !== [])
        <x-ui.card title="Posting changes" description="Measured against the stock right now" class="mt-6" data-count-changes>
            <ul class="divide-y divide-line text-sm">
                @foreach ($changes as $change)
                    @php($unit = $change['product']->unit)
                    <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="change-{{ $change['product']->id }}">
                        <span class="text-ink">{{ $change['product']->name }}{{ $change['partly'] ? ' (not every line counted)' : '' }}</span>
                        <span @class(['font-semibold', 'text-danger' => $change['change'] < 0, 'text-success' => $change['change'] > 0, 'text-ink-faint' => $change['change'] == 0])>
                            {{ $unit->amount($change['held']) }} → {{ $unit->amount($change['counted']) }}
                        </span>
                    </li>
                @endforeach
            </ul>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line p-4">
                <x-ui.error :messages="$errors->get('post')" />
                <p class="text-xs text-ink-faint">Less is written off as a count correction; more comes in at the last cost. Products with nothing counted stay as they are.</p>
                @if ($canPost)
                    <x-ui.button wire:click="post" confirm="Post {{ $count->reference() }}? Stock is set to what was counted." data-post-count>Post count</x-ui.button>
                @else
                    <p class="text-sm text-ink-muted">Someone who can adjust stock posts it.</p>
                @endif
            </div>
        </x-ui.card>
    @endif
</div>
