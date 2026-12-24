@use('Illuminate\Support\Str')

@props([
    // ParcelRefusals::forPhone() or one of forPhones()'s entries; null or nothing against the number shows nothing.
    'flag' => null,
])

@if ($flag !== null && ($flag['count'] ?? 0) + ($flag['returns'] ?? 0) > 0)
    @php
        $parts = array_filter([
            ($flag['count'] ?? 0) > 0 ? 'refused '.$flag['count'].' '.Str::plural('parcel', $flag['count']) : null,
            ($flag['returns'] ?? 0) > 0 ? 'returned '.$flag['returns'].' '.Str::plural('order', $flag['returns']) : null,
        ]);
        $title = 'This number '.implode(' and ', $parts).' before. Confirm the order first, or ask for an advance.';
    @endphp
    <x-ui.badge variant="danger" {{ $attributes->merge(['data-risky-customer' => true, 'title' => $title]) }}>
        Risky: {{ implode(', ', $parts) }}
    </x-ui.badge>
@endif
