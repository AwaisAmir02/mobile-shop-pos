{{-- A customer's own booking, from the private link they got when booking. --}}
@extends('booking.layout')
@use('App\Enums\AppointmentStatus')

@section('title', 'Your booking')
@section('marker', 'data-booking-appointment')

@section('content')
    @php($status = $booking->status)
    <div class="mt-5 rounded-2xl border border-line bg-surface p-4">
        <p class="font-semibold text-ink">{{ $when }}</p>
        <p class="mt-1 text-sm text-ink-muted" data-booking-status>{{ $status->label() }}</p>
        @if ($status === AppointmentStatus::Booked && $booking->starts_at->isFuture())
            <button type="button" class="mt-4 rounded-full border border-danger/30 px-4 py-1.5 text-sm font-semibold text-danger" data-cancel>Cancel this booking</button>
        @endif
    </div>
    <p class="mt-3 text-sm text-ink-muted">Keep this page's link to see or cancel your booking. To change the time, cancel and book again, or call the shop.</p>
@endsection

@section('script')
    <script>
        document.querySelector('[data-cancel]')?.addEventListener('click', async (e) => {
            if (!confirm('Cancel this booking?')) return;
            e.target.disabled = true;
            const body = await hokPost(@json(route('booking.cancel', [$token, $booking->public_token])));
            hokSay(body.message, body.ok);
            if (body.ok) { e.target.remove(); document.querySelector('[data-booking-status]').textContent = 'Cancelled'; } else { e.target.disabled = false; }
        });
    </script>
@endsection
