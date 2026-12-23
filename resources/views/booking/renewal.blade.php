{{-- A member's automatic renewal (App\Http\Controllers\AutoRenewalController): approve it once in Safepay's checkout. --}}
@extends('booking.layout')

@section('title', 'Automatic renewal')
@section('marker', 'data-auto-renewal')

@section('content')
    <div class="mt-5 rounded-2xl border border-line bg-surface p-4">
        <p class="font-semibold text-ink">{{ $renewal->plan?->name }} · Rs {{ number_format((float) $renewal->plan?->price, 0) }} · {{ $renewal->plan?->termLabel() }}</p>
        <p class="mt-1 text-sm text-ink-muted">For {{ $renewal->customer?->name }}</p>

        @if ($error)
            <p class="mt-3 text-sm font-medium text-danger" data-renewal-error>{{ $error }}</p>
        @endif

        @if ($charging)
            <p class="mt-3 text-sm font-medium text-success" data-renewal-active>Your membership renews by itself through Safepay. To stop it, cancel it in Safepay or ask the shop.</p>
        @elseif ($stopped)
            <p class="mt-3 text-sm text-ink-muted" data-renewal-stopped>Automatic renewal is off for this membership. Ask the shop for a new link to turn it on again.</p>
        @elseif ($returned)
            <p class="mt-3 text-sm text-ink-muted" data-renewal-returned>Thank you. Once Safepay confirms it, your membership renews by itself and you'll get the bill each time.
                You can close this page.</p>
        @else
            <p class="mt-3 text-sm text-ink-muted">Approve it once with your card in Safepay's secure checkout. Safepay then charges it each time it is due, and the shop
                renews your membership. Your card details stay with Safepay; the shop never sees them.</p>
            <a href="{{ route('auto-renew.start', $renewal->reference) }}" class="mt-4 inline-block rounded-full bg-primary px-5 py-2 text-sm font-semibold text-on-primary"
                data-renewal-start>Set up with Safepay</a>
        @endif
    </div>
@endsection
