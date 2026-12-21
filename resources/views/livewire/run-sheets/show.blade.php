<?php

use App\Actions\ParcelDeliveries;
use App\Actions\RunSheets;
use App\Enums\DeliveryFailure;
use App\Enums\RunOutcome;
use App\Livewire\Concerns\Toasts;
use App\Models\RunSheet;
use App\Models\RunSheetItem;
use App\Services\RunSheetPdfService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One rider's run sheet: what they still have, and recording for a rider who has no phone. */
new #[Layout('layouts.app')] #[Title('Run Sheet')] class extends Component
{
    use Toasts;

    public RunSheet $sheet;
    public ?int $itemId = null;
    public string $receivedBy = '';
    public string $reason = '';
    public string $note = '';

    public function open(int $itemId, string $modal): void
    {
        $this->itemId = $this->item($itemId)->id;
        $this->reset('receivedBy', 'reason', 'note');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal === 'failed' ? 'run-failed' : 'run-done');
    }

    public function done(): void
    {
        $item = $this->item($this->itemId);
        $this->attempt(fn () => $item->is_return
            ? ParcelDeliveries::handBack($item->consignment, $this->receivedBy, Auth::id())
            : ParcelDeliveries::deliver($item->consignment, $this->receivedBy, null, null, Auth::id(), byRider: false), 'run-done');
    }

    public function failed(): void
    {
        $item = $this->item($this->itemId);
        $this->attempt(fn () => ParcelDeliveries::fail($item->consignment, $this->reason, $this->note, Auth::id()), 'run-failed');
    }

    public function bringBack(int $itemId): void
    {
        $item = $this->item($itemId);
        $this->attempt(fn () => RunSheets::bringBack($item, Auth::id()));
    }

    public function close(): void
    {
        $this->attempt(fn () => $this->sheet = RunSheets::close($this->sheet, Auth::id()));
    }

    public function print(RunSheetPdfService $pdf)
    {
        return $pdf->download($this->sheet);
    }

    protected function item(?int $id): RunSheetItem
    {
        return RunSheetItem::query()->where('run_sheet_id', $this->sheet->id)->with('consignment')->findOrFail((int) $id);
    }

    protected function attempt(\Closure $action, ?string $modal = null): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            if ($modal !== null && array_intersect(array_keys($e->errors()), ['received_by', 'reason', 'note']) !== []) {
                foreach ($e->errors() as $key => $messages) {
                    $this->addError($key === 'received_by' ? 'receivedBy' : $key, $messages[0]);
                }
            } else {
                $this->toastError(collect($e->errors())->flatten()->first());
            }

            return;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess('Saved.');
    }

    public function with(): array
    {
        $items = $this->sheet->items()->with('consignment')->get();
        $delivered = $items->where('outcome', RunOutcome::Delivered);

        return [
            'items' => $items->sortBy(fn (RunSheetItem $item) => $item->outcome === null ? 0 : 1)->values(),
            'rider' => $this->sheet->rider,
            'left' => $items->whereNull('outcome')->count(),
            'toCollect' => round((float) $items->whereNull('outcome')->where('is_return', false)->sum(fn ($item) => (float) $item->consignment->cod_amount), 2),
            'collected' => round((float) $delivered->sum(fn ($item) => (float) $item->consignment->cod_amount), 2),
            'reasons' => DeliveryFailure::cases(),
            'current' => $this->itemId ? $items->firstWhere('id', $this->itemId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('run-sheets.index') }}" back-label="Run Sheets" :subtitle="$rider->name().' · '.$sheet->run_date->format('d M Y')">{{ $sheet->number() }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-3" data-page-actions>
        <x-ui.badge :variant="$sheet->status->badge()">{{ $sheet->status->label() }}</x-ui.badge>
        <span class="grow"></span>
        <x-ui.button variant="secondary" wire:click="print">Print Sheet</x-ui.button>
        @if ($sheet->isOut())<x-ui.button wire:click="close" confirm="Close this sheet? Parcels that weren't delivered are back at the office." confirm-label="Close Sheet" data-close-sheet>Close Sheet</x-ui.button>@endif
    </div>

    <x-ui.card>
        <dl class="grid gap-4 text-sm sm:grid-cols-3">
            <div><dt class="text-xs text-ink-faint">Still with the rider</dt><dd class="text-base font-bold tabular-nums text-ink" data-left>{{ $left }} of {{ $items->count() }}</dd></div>
            <div><dt class="text-xs text-ink-faint">Cash still to collect</dt><dd class="text-base font-bold tabular-nums text-ink">Rs {{ number_format($toCollect) }}</dd></div>
            <div><dt class="text-xs text-ink-faint">Cash collected on this sheet</dt><dd class="text-base font-bold tabular-nums text-ink" data-collected>Rs {{ number_format($collected) }}</dd></div>
        </dl>
    </x-ui.card>

    <x-ui.table class="mt-4" :headers="['Parcel', 'For', 'COD', 'What happened', '']" data-run-items>
        @foreach ($items as $item)
            <tr wire:key="item-{{ $item->id }}">
                <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $item->consignment) }}" wire:navigate class="font-semibold text-link">{{ $item->consignment->tracking_number }}</a></td>
                <td class="px-4 py-2.5 text-sm text-ink">{{ $item->is_return ? $item->consignment->sender_name.' (return)' : $item->consignment->receiver_name }}<span class="block text-xs text-ink-faint">{{ $item->is_return ? $item->consignment->sender_phone : $item->consignment->city_name.' · '.$item->consignment->receiver_phone }}</span></td>
                <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink">{{ ! $item->is_return && (float) $item->consignment->cod_amount > 0 ? 'Rs '.number_format((float) $item->consignment->cod_amount) : '—' }}</td>
                <td class="px-4 py-2.5 text-sm">
                    @if ($item->outcome)<x-ui.badge :variant="$item->outcome->badge()">{{ $item->outcome->label() }}</x-ui.badge>@if ($item->reason)<span class="block text-xs text-ink-faint">{{ $item->reason }}</span>@endif
                    @else<span class="text-ink-faint">With the rider</span>@endif
                </td>
                <td class="px-4 py-2.5 text-right text-sm">
                    @if ($item->outcome === null && $sheet->isOut())
                        <x-ui.button size="sm" variant="ghost" wire:click="open({{ $item->id }}, 'done')">{{ $item->is_return ? 'Handed Back' : 'Delivered' }}</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" wire:click="open({{ $item->id }}, 'failed')">{{ $item->is_return ? 'Not Taken' : 'Not Delivered' }}</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" wire:click="bringBack({{ $item->id }})">Not Tried</x-ui.button>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>

    <x-ui.modal name="run-done" max-width="md">
        <form wire:submit="done" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $current?->is_return ? 'Handed back' : 'Delivered' }} {{ $current?->consignment->tracking_number }}</h2>
            @if ($current && ! $current->is_return)<p class="text-sm text-ink-muted">For a rider without a phone. There is no photo, and the history says the office recorded it.@if ((float) $current->consignment->cod_amount > 0) The rider now owes you Rs {{ number_format((float) $current->consignment->cod_amount) }}.@endif</p>@endif
            <x-ui.field label="Who took it" name="receivedBy" for="runReceivedBy"><x-ui.input wire:model="receivedBy" id="runReceivedBy" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'run-done' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="run-failed" max-width="md">
        <form wire:submit="failed" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Not delivered {{ $current?->consignment->tracking_number }}</h2>
            <x-ui.field label="Why" name="reason" for="runReason">
                <select wire:model="reason" id="runReason" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($reasons as $case)<option value="{{ $case->value }}">{{ $case->label() }}</option>@endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Note" name="note" for="runNote" help="Optional"><x-ui.input wire:model="note" id="runNote" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'run-failed' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
