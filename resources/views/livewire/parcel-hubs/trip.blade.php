<?php

use App\Actions\CourierManifests;
use App\Actions\ParcelHubs;
use App\Enums\ManifestStatus;
use App\Livewire\Concerns\ScansParcels;
use App\Livewire\Concerns\Toasts;
use App\Models\CourierBagItem;
use App\Models\CourierManifest;
use App\Services\CourierManifestPdfService;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One trip between two branches (Courier Network N1): what is on it, scanning it in, and closing it with whatever is missing. */
new #[Layout('layouts.app')] #[Title('Trip')] class extends Component
{
    use ScansParcels, Toasts;

    public CourierManifest $manifest;

    public function arrive(): void
    {
        $shop = Auth::user()->shop;
        $here = BranchContext::current()->recordingBranchIdFor($shop->id);
        $this->scanEach(fn (string $number) => ParcelHubs::scan($shop, $number, $here, Auth::id())['message']);
        $this->manifest = $this->manifest->fresh();
    }

    protected function attempt(\Closure $action, string $done): void
    {
        try {
            $result = $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->manifest = $this->manifest->fresh();
        is_int($result) && $result > 0 ? $this->toastError($result === 1 ? '1 parcel is missing.' : $result.' parcels are missing.') : $this->toastSuccess($done);
    }

    public function close(): void
    {
        $this->attempt(fn () => CourierManifests::close($this->manifest, Auth::id()), 'Trip closed.');
    }

    public function cancel(): void
    {
        $this->attempt(fn () => CourierManifests::cancel($this->manifest, Auth::id()), 'Trip cancelled. Everything is back at '.$this->manifest->fromBranch?->name.'.');
    }

    public function print(CourierManifestPdfService $manifests)
    {
        return $manifests->download($this->manifest);
    }

    public function with(): array
    {
        $items = $this->manifest->items()->withoutGlobalScopes()->with(['bag.toBranch', 'consignment', 'receivedBranch'])->get();
        $here = BranchContext::current()->recordingBranchIdFor($this->manifest->shop_id);

        return [
            'items' => $items,
            'inBags' => CourierBagItem::withoutGlobalScopes()->whereIn('courier_bag_id', $items->pluck('courier_bag_id')->filter())->selectRaw('courier_bag_id, count(*) as total')->groupBy('courier_bag_id')->toBase()->pluck('total', 'courier_bag_id'),
            'atDestination' => $here === $this->manifest->to_branch_id,
            'destination' => $this->manifest->toBranch?->name,
        ];
    }
}; ?>

@php($at = fn ($time) => $time?->timezone('Asia/Karachi')->format('d M, g:i a'))
<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('parcel-hubs.index', ['tab' => 'trips']) }}" back-label="Hubs & Bags" :subtitle="$manifest->fromBranch?->name.' to '.$destination.', left '.$at($manifest->sent_at)">{{ $manifest->number() }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2" data-page-actions>
        <x-ui.badge :variant="$manifest->status->badge()" data-trip-status>{{ $manifest->status->label() }}</x-ui.badge>
        <span class="text-sm text-ink-muted">{{ collect([$manifest->vehicle, $manifest->driver, $manifest->driver_phone])->filter()->implode(' · ') }}</span>
        <span class="grow"></span>
        @if ($items->isNotEmpty())<x-ui.button variant="secondary" wire:click="print">Print Manifest</x-ui.button>@endif
        @if ($manifest->status === ManifestStatus::OnTheWay)
            @if ($items->whereNotNull('received_at')->isEmpty())<x-ui.button variant="ghost" wire:click="cancel" confirm="Cancel this trip? Everything on it goes back to {{ $manifest->fromBranch?->name }}." confirm-label="Cancel Trip">Cancel Trip</x-ui.button>@endif
            @if ($atDestination)<x-ui.button wire:click="close" confirm="Close this trip? Anything you haven't scanned in will be marked as missing." confirm-label="Close Trip" data-close-trip>Close Trip</x-ui.button>@endif
        @endif
    </div>

    @if ($manifest->status === ManifestStatus::OnTheWay)
        <x-ui.card :title="$atDestination ? 'Scan in what came off the vehicle' : 'On its way to '.$destination" class="mb-4">
            @if ($atDestination)
                <form wire:submit="arrive" class="flex flex-wrap items-end gap-2" data-trip-arrivals>
                    <div class="w-64"><x-ui.input wire:model="scan" aria-label="Scan a bag or parcel" placeholder="Scan a bag or parcel" autocomplete="off" autofocus /></div>
                    <x-ui.button type="submit">Scan In</x-ui.button>
                </form>
                @include('livewire.parcel-hubs._scanned')
            @else
                <p class="text-sm text-ink-muted">Whoever is at {{ $destination }} scans it in there. It closes by itself once everything is in.</p>
            @endif
        </x-ui.card>
    @endif

    @if ($items->isEmpty())
        <x-ui.empty-state title="Nothing on it" description="This trip was cancelled, and what was on it went back." />
    @else
        <x-ui.table :headers="['Bag or parcel', 'Going to', 'Parcels', 'Scanned in']" data-trip-items>
            @foreach ($items as $item)
                <tr wire:key="item-{{ $item->id }}">
                    <td class="px-4 py-2.5 text-sm">@if ($item->bag)<a href="{{ route('parcel-hubs.bag', $item->bag) }}" wire:navigate class="font-semibold text-link">{{ $item->bag->number }}</a>@else<a href="{{ route('parcels.show', $item->consignment) }}" wire:navigate class="font-semibold text-link">{{ $item->consignment->tracking_number }}</a>@endif</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $item->bag ? $item->bag->toBranch?->name : $item->consignment->city_name }}</td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $item->bag ? ($inBags[$item->courier_bag_id] ?? 0) : 1 }}</td>
                    <td class="px-4 py-2.5 text-sm">
                        @if ($item->received_at)<span class="text-ink">{{ $at($item->received_at) }}</span>@if ($item->received_branch_id !== $manifest->to_branch_id)<span class="block text-xs font-semibold text-danger">at {{ $item->receivedBranch?->name }}</span>@endif
                        @elseif ($manifest->status === ManifestStatus::Short)<x-ui.badge variant="danger">Missing</x-ui.badge>
                        @else<span class="text-ink-faint">Not yet</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</div>
