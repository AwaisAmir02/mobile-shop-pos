@use('App\Services\Billing\Entitlements')
@props(['table', 'order' => null, 'booking' => null, 'floor' => false])
{{-- One table on Food Orders with its live status: taken (its open order), booked soon, or free. On the floor plan it sits at its spot. --}}
@php
    $place = $floor ? 'absolute w-32 -translate-x-1/2 -translate-y-1/2 px-3 py-2' : 'w-full px-4 py-3';
    $style = $floor ? 'left: '.$table->floor_x.'%; top: '.$table->floor_y.'%;' : null;
    $bookedAt = $booking?->starts_at->timezone(Entitlements::TIMEZONE)->format('g:i a');
@endphp
@if ($order)
    <a href="{{ route('food-orders.show', $order) }}" wire:navigate data-table="{{ $table->id }}" data-taken {{ $attributes }} @if ($style) style="{{ $style }}" @endif
        class="{{ $place }} block rounded-2xl border border-primary/30 bg-primary-soft text-left text-on-primary-soft shadow-soft">
        <span class="block text-base font-bold">{{ $table->name }}</span>
        <span class="block text-xs">#{{ $order->number }} · Rs {{ number_format($order->itemsTotal(), 0) }}</span>
        <span class="block truncate text-xs">{{ $order->waiter?->name ?? 'No waiter' }}{{ $order->unsentCount() > 0 ? ' · '.$order->unsentCount().' not sent' : '' }}</span>
        @if ($order->pendingCount() > 0)
            <span class="mt-1 block text-xs font-bold" data-guest-waiting>{{ $order->pendingCount() }} from the table QR to approve</span>
        @endif
    </a>
@else
    <button type="button" wire:click="startOrder('dine_in', {{ $table->id }})" data-table="{{ $table->id }}" {{ $attributes }} @if ($style) style="{{ $style }}" @endif
        class="{{ $place }} block rounded-2xl border {{ $booking ? 'border-warning/50' : 'border-line' }} bg-surface text-left shadow-soft hover:border-line-strong">
        <span class="block text-base font-bold text-ink">{{ $table->name }}</span>
        <span class="block text-xs text-ink-faint">{{ $floor ? 'Free' : ($table->area ?: 'Free') }}{{ $table->seats ? ' · '.$table->seats.' seats' : '' }}</span>
        @if ($booking)
            <span class="mt-1 block text-xs font-semibold text-warning" data-booked="{{ $table->id }}">Booked {{ $bookedAt }} · {{ $booking->name }} ({{ $booking->party_size }})</span>
        @endif
    </button>
@endif
