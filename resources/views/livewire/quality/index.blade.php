<?php

use App\Enums\InspectionStatus;
use App\Enums\RejectedGoodsStatus;
use App\Models\Inspection;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Inspections: what is waiting to be inspected, what is waiting to go back, and what was inspected. */
new #[Layout('layouts.app')] #[Title('Quality')] class extends Component
{
    use WithPagination;

    public const SHOWS = ['awaiting' => 'Waiting', 'to-return' => 'To return', 'done' => 'Done', 'all' => 'All'];

    #[Url]
    public string $show = 'awaiting';

    #[Url]
    public string $search = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    public function with(): array
    {
        $term = trim($this->search);
        $show = array_key_exists($this->show, self::SHOWS) ? $this->show : 'awaiting';

        return [
            'shows' => self::SHOWS,
            'counts' => [
                'awaiting' => Inspection::query()->where('status', InspectionStatus::Awaiting->value)->count(),
                'to-return' => Inspection::query()->where('return_status', RejectedGoodsStatus::AwaitingReturn->value)->where('status', InspectionStatus::Done->value)->count(),
            ],
            'inspections' => Inspection::query()->with(['product', 'vendor'])
                ->when($show === 'awaiting', fn ($q) => $q->where('status', InspectionStatus::Awaiting->value))
                ->when($show === 'to-return', fn ($q) => $q->where('status', InspectionStatus::Done->value)->where('return_status', RejectedGoodsStatus::AwaitingReturn->value))
                ->when($show === 'done', fn ($q) => $q->where('status', InspectionStatus::Done->value))
                ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', '%'.$term.'%'))
                    ->orWhereHas('vendor', fn ($v) => $v->where('name', 'like', '%'.$term.'%'))))
                ->latest('id')->paginate(50),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="What arrived or was made, checked before it counts as stock">Quality</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="quality" label="Quality sections" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <x-ui.segmented class="w-full sm:w-96" name="show" wire:model.live="show" :options="$shows" label="Show" />
        <div class="w-full max-w-xs"><x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Find a product or supplier" aria-label="Find a product or supplier" /></div>
    </div>

    <p class="mb-3 text-sm text-ink-muted" data-quality-counts>{{ $counts['awaiting'] }} awaiting inspection · {{ $counts['to-return'] }} to go back to the supplier</p>

    @if ($inspections->isEmpty())
        <x-ui.empty-state title="Nothing here" description="Goods for products with checks on arrival wait here when they are received, until someone inspects them." />
    @else
        <x-ui.table stack :headers="['Inspection', 'Product', 'Supplier', 'Quantity', 'Result']" data-inspections>
            @foreach ($inspections as $inspection)
                @php($unit = $inspection->product?->unit)
                <tr wire:key="inspection-{{ $inspection->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold">
                        <a href="{{ route('quality.inspection', $inspection) }}" wire:navigate class="text-link hover:underline">{{ $inspection->reference() }}</a>
                        <span class="block text-xs font-normal text-ink-faint">{{ $inspection->stage->label() }} · {{ $inspection->received_on->format('d M Y') }}</span>
                    </td>
                    <td data-label="Product" class="px-4 py-2.5 text-sm text-ink">{{ $inspection->product?->name }}</td>
                    <td data-label="Supplier" class="px-4 py-2.5 text-sm text-ink-muted">{{ $inspection->vendor?->name ?? '—' }}</td>
                    <td data-label="Quantity" class="px-4 py-2.5 text-sm text-ink-muted">{{ $unit?->amount($inspection->quantity) }}</td>
                    <td data-label="Result" class="px-4 py-2.5 text-sm">
                        @if ($inspection->isAwaiting() || $inspection->cancelled_at !== null)
                            <x-ui.badge :variant="$inspection->status->variant()">{{ $inspection->status->label() }}</x-ui.badge>
                        @else
                            <span class="text-ink">{{ $unit?->amount($inspection->accepted) }} passed</span>
                            @if ((float) $inspection->rejected > 0)
                                <span class="block text-xs text-danger">{{ $unit?->amount($inspection->rejected) }} failed{{ $inspection->return_status ? ' · '.mb_strtolower($inspection->return_status->label()) : '' }}</span>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $inspections->links() }}</div>
    @endif
</div>
