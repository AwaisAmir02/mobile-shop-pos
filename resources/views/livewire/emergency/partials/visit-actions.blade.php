{{-- An arrival's visit (emergency.index): the ER doctor's record for clinical staff in scope, and the desk's bill. --}}
@if ($allowed && $recordOn && $a->visit_id)
    <x-ui.button size="sm" variant="ghost" href="{{ route('visits.show', $a->visit_id) }}" wire:navigate data-er-record>Record</x-ui.button>
@endif
@if ($billOn)
    @if ($a->visit?->sale_id)
        <x-ui.badge variant="success" data-er-billed>Billed</x-ui.badge>
    @else
        <x-ui.button size="sm" variant="secondary" wire:click="openErBill({{ $a->id }})" data-er-bill>Bill</x-ui.button>
    @endif
@endif
