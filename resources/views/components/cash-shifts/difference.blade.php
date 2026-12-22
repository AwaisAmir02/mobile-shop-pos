@props(['amount'])

{{-- A shift count's difference: matched, short (red) or over (green). --}}
@php($amount = $amount === null ? null : (float) $amount)

@if ($amount === null)
    <span {{ $attributes->class('text-ink-faint') }}>—</span>
@elseif (abs($amount) < 0.005)
    <span {{ $attributes->class('font-semibold text-success') }} data-shift-difference="0">Matched</span>
@else
    <span {{ $attributes->class(['font-semibold', 'text-danger' => $amount < 0, 'text-success' => $amount > 0]) }} data-shift-difference="{{ $amount }}">
        Rs {{ number_format(abs($amount), 2) }} {{ $amount < 0 ? 'short' : 'over' }}
    </span>
@endif
