{{-- A waitlist place, from its private link: an offered place can be taken here while it is held. --}}
@extends('booking.layout')
@use('App\Enums\WaitlistStatus')
@use('App\Support\BookingSettings')

@section('title', 'Your waitlist place')
@section('marker', 'data-booking-waitlist')

@section('content')
    <div class="mt-5 rounded-2xl border border-line bg-surface p-4">
        <p class="font-semibold text-ink">{{ $entry->serviceItem?->name }} · {{ $when }}</p>
        @if ($entry->holdsPlace())
            <p class="mt-1 text-sm font-medium text-success" data-waitlist-offer>A place has opened, and it's held for you until
                {{ $entry->offer_expires_at->copy()->timezone(BookingSettings::TIMEZONE)->format('g:i A') }}.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <button type="button" class="rounded-full bg-primary px-5 py-2 text-sm font-semibold text-on-primary" data-take>Book it</button>
                <button type="button" class="rounded-full border border-line px-4 py-2 text-sm" data-leave>No thanks</button>
            </div>
        @elseif ($entry->status === WaitlistStatus::Waiting)
            <p class="mt-1 text-sm text-ink-muted" data-waitlist-waiting>You're on the waitlist. If a place opens we'll message you on WhatsApp.</p>
            <button type="button" class="mt-4 rounded-full border border-line px-4 py-1.5 text-sm" data-leave>Leave the waitlist</button>
        @elseif ($entry->status === WaitlistStatus::Booked)
            <p class="mt-1 text-sm font-medium text-success">You're booked in.</p>
            @if ($manage)
                <a href="{{ $manage }}" class="mt-3 inline-block text-sm text-link">See your booking</a>
            @endif
        @else
            <p class="mt-1 text-sm text-ink-muted" data-waitlist-closed>This waitlist place has ended. You can book another time on
                <a class="text-link" href="{{ route('booking.show', $token) }}">the booking page</a>.</p>
        @endif
    </div>
@endsection

@section('script')
    <script>
        const done = (body, button) => {
            hokSay(body.message + (body.link ? ' ' : ''), body.ok);
            if (body.ok) {
                document.querySelectorAll('[data-take], [data-leave]').forEach((b) => b.remove());
                if (body.link) { const a = document.createElement('a'); a.href = body.link; a.className = 'ml-1 text-link'; a.textContent = 'See your booking';
                    document.querySelector('[data-message]').appendChild(a); }
            } else { button.disabled = false; }
        };
        document.querySelector('[data-take]')?.addEventListener('click', async (e) => {
            e.target.disabled = true;
            done(await hokPost(@json(route('booking.take', [$token, $entry->token]))), e.target);
        });
        document.querySelector('[data-leave]')?.addEventListener('click', async (e) => {
            e.target.disabled = true;
            done(await hokPost(@json(route('booking.leave', [$token, $entry->token]))), e.target);
        });
    </script>
@endsection
