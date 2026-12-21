<?php

use App\Actions\Consignments;
use App\Actions\CourierBags;
use App\Enums\BagStatus;
use App\Livewire\Concerns\ScansParcels;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\CourierBag;
use App\Services\CourierBagTagPdfService;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One bag (Courier Network N1): packing it, sealing it, and scanning its parcels out at the other end. */
new #[Layout('layouts.app')] #[Title('Bag')] class extends Component
{
    use ScansParcels, Toasts;

    public CourierBag $bag;
    public string $seal = '';
    public string $note = '';

    public function scanParcel(): void
    {
        $this->scanEach(function (string $number) {
            if ($this->bag->status === BagStatus::Opening) {
                return CourierBags::scanOut($this->bag, $number, Auth::id());
            }

            $parcel = Consignments::find($this->bag->shop_id, $number) ?? throw ValidationException::withMessages(['scan' => 'No parcel has the number '.mb_substr($number, 0, 40).'.']);
            $parcel = CourierBags::add($this->bag, $parcel, Auth::id());

            return $parcel->tracking_number.' is in: '.$parcel->city_name.', '.$parcel->receiver_name.'.';
        });
        $this->bag = $this->bag->fresh();
    }

    protected function attempt(\Closure $action, string $done, ?string $modal = null): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();
            isset($e->errors()['note']) ? $this->addError('note', $message) : $this->toastError($message);

            return;
        }

        $this->bag = $this->bag->fresh();
        $this->reset('scanned', 'note');

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($done);
    }

    public function takeOut(int $parcelId): void
    {
        $this->attempt(fn () => CourierBags::takeOut($this->bag, Consignment::withoutGlobalScopes()->where('shop_id', $this->bag->shop_id)->findOrFail($parcelId), Auth::id()), 'Taken out.');
    }

    public function sealBag(): void
    {
        $this->attempt(fn () => CourierBags::seal($this->bag, $this->seal), 'Sealed. Print its tag, then put it on a trip.');
    }

    public function unseal(): void
    {
        $this->attempt(fn () => CourierBags::unseal($this->bag), 'Open again.');
    }

    public function open(): void
    {
        $this->attempt(fn () => CourierBags::open($this->bag, BranchContext::current()->recordingBranchIdFor($this->bag->shop_id), Auth::id()), 'Scan its parcels out now.');
    }

    public function finish(): void
    {
        $missing = 0;
        $this->attempt(function () use (&$missing) {
            $missing = CourierBags::finish($this->bag, Auth::id());
        }, 'Bag done.');

        if ($missing > 0) {
            $this->toastError($missing === 1 ? '1 parcel wasn\'t in it. It is under Missing.' : $missing.' parcels weren\'t in it. They are under Missing.');
        }
    }

    public function discard(): void
    {
        $this->attempt(fn () => CourierBags::discard($this->bag), 'Bag closed.');
    }

    public function markLost(): void
    {
        $this->attempt(fn () => CourierBags::markLost($this->bag, Auth::id(), $this->note), 'Marked as lost, with every parcel in it.', 'bag-lost');
    }

    public function tag(CourierBagTagPdfService $tags)
    {
        return $tags->download($this->bag);
    }

    public function with(): array
    {
        return [
            'items' => $this->bag->items()->withoutGlobalScopes()->with('consignment')->get(),
            'here' => BranchContext::current()->recordingBranchIdFor($this->bag->shop_id),
            'travelled' => $this->bag->status === BagStatus::Sealed && $this->bag->hasTravelled(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('parcel-hubs.index', ['tab' => 'bags']) }}" back-label="Hubs & Bags" :subtitle="$bag->fromBranch?->name.' to '.$bag->toBranch?->name">{{ $bag->number }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2" data-page-actions>
        <x-ui.badge :variant="$bag->status->badge()" data-bag-status>{{ $bag->status->label() }}</x-ui.badge>
        @if ($bag->missing_since)<x-ui.badge variant="danger">Missing</x-ui.badge>@endif
        <span class="text-sm text-ink-muted">{{ $bag->currentBranch ? 'At '.$bag->currentBranch->name : '' }}{{ $bag->seal_number ? ' · seal '.$bag->seal_number : '' }}</span>
        <span class="grow"></span>
        @if (in_array($bag->status, [BagStatus::Packing, BagStatus::Sealed], true) && $items->isNotEmpty())<x-ui.button variant="secondary" wire:click="tag">Print Tag</x-ui.button>@endif
        @if ($bag->status === BagStatus::Sealed && ! $travelled)<x-ui.button variant="ghost" wire:click="unseal">Unseal</x-ui.button>@endif
        @if ($travelled && $bag->current_branch_id === $here)<x-ui.button wire:click="open" :confirm="$bag->to_branch_id !== $here ? 'This bag is for '.$bag->toBranch?->name.'. Open it here anyway?' : null" data-open-bag>Open Bag</x-ui.button>@endif
        @if ($bag->status === BagStatus::Opening)<x-ui.button wire:click="finish" confirm="Finish? Parcels you haven't scanned out will be marked as missing." confirm-label="Finish" data-finish-bag>Finish</x-ui.button>@endif
        @if ($bag->status === BagStatus::Packing && $items->isEmpty())<x-ui.button variant="ghost" wire:click="discard">Don't Need It</x-ui.button>@endif
        @if ($bag->missing_since && $bag->status === BagStatus::OnTheWay)<x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'bag-lost' })">Mark as Lost</x-ui.button>@endif
    </div>

    @if ($bag->status === BagStatus::Packing || $bag->status === BagStatus::Opening)
        <x-ui.card :title="$bag->status === BagStatus::Packing ? 'Scan parcels in' : 'Scan parcels out'" class="mb-4">
            <div class="flex flex-wrap items-end justify-between gap-4">
                <form wire:submit="scanParcel" class="flex items-end gap-2" data-bag-scan>
                    <div class="w-64"><x-ui.input wire:model="scan" aria-label="Scan a parcel" placeholder="Scan a parcel" autocomplete="off" autofocus /></div>
                    <x-ui.button type="submit" variant="secondary">{{ $bag->status === BagStatus::Packing ? 'Add' : 'Scan Out' }}</x-ui.button>
                </form>
                @if ($bag->status === BagStatus::Packing)
                    <form wire:submit="sealBag" class="flex items-end gap-2" data-seal-bag>
                        <div class="w-44"><x-ui.input wire:model="seal" aria-label="Seal number" placeholder="Seal no. (optional)" /></div>
                        <x-ui.button type="submit">Seal Bag</x-ui.button>
                    </form>
                @endif
            </div>
            @include('livewire.parcel-hubs._scanned')
        </x-ui.card>
    @endif

    @if ($items->isEmpty())
        <x-ui.empty-state title="Nothing in it yet" description="Scan each parcel as you put it in." />
    @else
        <x-ui.table :headers="['Parcel', 'To', 'COD', '']" data-bag-items>
            @foreach ($items as $item)
                @php($parcel = $item->consignment)
                <tr wire:key="item-{{ $item->id }}">
                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $parcel->status === \App\Enums\ConsignmentStatus::Returning ? $parcel->sender_name : $parcel->receiver_name }}<span class="block text-xs text-ink-faint">{{ $parcel->status === \App\Enums\ConsignmentStatus::Returning ? 'Going back to the shipper' : $parcel->city_name }}</span></td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount) : '—' }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        @if ($bag->status === BagStatus::Packing)<x-ui.button size="sm" variant="ghost" wire:click="takeOut({{ $parcel->id }})">Take Out</x-ui.button>
                        @elseif ($item->received_at)<x-ui.badge variant="success">Scanned out</x-ui.badge>
                        @elseif ($bag->status === BagStatus::Emptied)<x-ui.badge variant="danger">Wasn't in it</x-ui.badge>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="bag-lost" max-width="md">
        <form wire:submit="markLost" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Mark this bag as lost?</h2>
            <p class="text-sm text-ink-muted">Every parcel in it is marked as lost. Shippers aren't charged for them, and no COD is collected.</p>
            <x-ui.field label="What happened" name="note" for="bagLostNote"><x-ui.input wire:model="note" id="bagLostNote" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bag-lost' })">Back</x-ui.button><x-ui.button type="submit" variant="danger">Mark as Lost</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
