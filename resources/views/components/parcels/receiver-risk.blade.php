@use('Illuminate\Support\Str')

@props([
    // ReceiverRisk::check() or one of forParcels()'s entries; null shows nothing.
    'risk' => null,
    // A short badge on lists; the full sentence on a booking or parcel page.
    'full' => false,
])

@if ($risk !== null)
    @php
        $parts = array_filter([
            $risk['returned'] > 0 ? $risk['returned'].' sent back' : null,
            $risk['refused'] > 0 ? $risk['refused'].' refused at the door' : null,
        ]);
        $by = implode(' and ', array_filter([$risk['phone'] ? 'this phone' : null, $risk['address'] ? 'this address' : null]));
        $sentence = 'Earlier parcels to '.$by.': '.implode(', ', $parts).'. Call the receiver before it goes out, or ask the shipper to confirm the order.';
    @endphp
    @if ($full)
        <x-ui.alert variant="warning" title="Risky receiver" {{ $attributes->merge(['data-risky-receiver' => true]) }}>
            {{ $sentence }}
            @if (($risk['tracking'] ?? []) !== [])<span class="block text-xs">{{ implode(', ', $risk['tracking']) }}</span>@endif
        </x-ui.alert>
    @else
        <x-ui.badge variant="danger" {{ $attributes->merge(['data-risky-receiver' => true, 'title' => $sentence]) }}>Risky: {{ implode(', ', $parts) }}</x-ui.badge>
    @endif
@endif
