{{--
    The booking page: choose a service, a day and a time, then book with a name
    and mobile number. A full time can be waitlisted instead. Times come from
    the server (booking.slots) and are checked again when booking.
--}}
@extends('booking.layout')

@section('title', 'Book online')
@section('marker', 'data-booking-page')

@section('content')
    <p class="mt-1 text-sm text-ink-muted">Choose a service and a time that suits you. You'll get a link to see or cancel your booking.</p>

    @if ($services === [])
        <div class="mt-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm font-medium text-warning" data-nothing>
            Nothing can be booked online right now. Please call the shop.</div>
    @else
        <form class="mt-5 space-y-4" data-booking-form onsubmit="return false">
            <section class="rounded-2xl border border-line bg-surface p-4">
                <h2 class="text-base font-bold text-ink">1. Service</h2>
                @foreach (collect($services)->groupBy('category')->sortKeys() as $category => $group)
                    <p class="mt-3 text-xs font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ $category }}</p>
                    <div class="mt-1 divide-y divide-line">
                        @foreach ($group as $service)
                            <label class="flex cursor-pointer items-center justify-between gap-3 py-2">
                                <span class="flex items-center gap-2">
                                    <input type="radio" name="service" value="{{ $service['id'] }}" data-service="{{ $service['id'] }}">
                                    <span>
                                        <span class="block font-semibold text-ink">{{ $service['name'] }}</span>
                                        <span class="block text-xs text-ink-muted">{{ $service['class'] ? 'Class · up to '.$service['places'].' people' : $service['minutes'].' min' }}</span>
                                    </span>
                                </span>
                                <span class="text-sm text-ink-muted">Rs {{ number_format($service['price'], 0) }}</span>
                            </label>
                        @endforeach
                    </div>
                @endforeach
                @if ($staff !== [])
                    <label class="mt-3 block text-sm text-ink-muted" data-staff-pick>With
                        <select name="staff" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                            <option value="">Anyone available</option>
                            @foreach ($staff as $person)
                                <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
            </section>

            <section class="rounded-2xl border border-line bg-surface p-4">
                <h2 class="text-base font-bold text-ink">2. Day and time</h2>
                <div class="mt-3 flex gap-2 overflow-x-auto pb-1" data-days>
                    @foreach ($days as $day)
                        <button type="button" data-day="{{ $day['date'] }}" @disabled($day['closed'])
                            class="shrink-0 rounded-xl border border-line px-3 py-2 text-sm text-ink disabled:opacity-40">{{ $day['label'] }}</button>
                    @endforeach
                </div>
                <p class="mt-3 text-sm text-ink-muted" data-slots-note>Choose a service, then a day.</p>
                <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-4" data-slots></div>
            </section>

            <section class="space-y-3 rounded-2xl border border-line bg-surface p-4">
                <h2 class="text-base font-bold text-ink">3. Your details</h2>
                <label class="block text-sm text-ink-muted">Your name<input name="name" required maxlength="100" autocomplete="name"
                    class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <label class="block text-sm text-ink-muted">Mobile number (WhatsApp)<input name="phone" required inputmode="tel" maxlength="20"
                    autocomplete="tel" placeholder="0300 1234567" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                {{-- Left empty by people; a bot fills it. --}}
                <div class="absolute -left-[9999px]" aria-hidden="true"><label>Company<input name="company" tabindex="-1" autocomplete="off"></label></div>
                <p class="text-sm font-semibold text-ink" data-chosen></p>
                <button type="button" class="w-full rounded-full bg-primary px-5 py-2.5 text-sm font-semibold text-on-primary disabled:opacity-50" data-submit disabled>Book</button>
            </section>
        </form>
    @endif
@endsection

@section('script')
    @if ($services !== [])
        <script>
            (() => {
                const form = document.querySelector('[data-booking-form]');
                const field = (n) => (form.querySelector('[name="' + n + '"]:checked') || form.querySelector('[name="' + n + '"]') || {}).value || '';
                const services = Object.fromEntries(@json($services).map((s) => [String(s.id), s]));
                const submit = document.querySelector('[data-submit]');
                const note = document.querySelector('[data-slots-note]');
                const grid = document.querySelector('[data-slots]');
                let day = null;
                let pick = null;

                const chosen = () => {
                    const service = services[field('service')];
                    document.querySelector('[data-chosen]').textContent = pick ? service.name + ', ' + pick.label : '';
                    submit.disabled = !pick;
                    submit.textContent = pick && !pick.open ? 'Join the waitlist' : 'Book';
                };
                const load = async () => {
                    pick = null;
                    chosen();
                    grid.textContent = '';
                    const service = services[field('service')];
                    const staff = document.querySelector('[data-staff-pick]');
                    if (staff) staff.style.display = service && !service.class ? '' : 'none';
                    if (!service || !day) return;
                    note.textContent = 'Loading times…';
                    const query = new URLSearchParams({ service: service.id, date: day, staff: service.class ? '' : field('staff') });
                    const res = await fetch(@json(route('booking.slots', $token)) + '?' + query, { headers: { 'Accept': 'application/json' } }).catch(() => null);
                    const body = res ? await res.json().catch(() => null) : null;
                    if (!body || !body.ok) { note.textContent = (body && body.message) || 'Times could not be loaded. Please try again.'; return; }
                    note.textContent = body.slots.length ? 'Greyed-out times are full: choose one to join its waitlist.' : 'No times left on this day. Try another day.';
                    body.slots.forEach((slot) => {
                        const b = document.createElement('button');
                        b.type = 'button';
                        b.dataset.slot = slot.time;
                        b.className = 'rounded-lg border px-2 py-2 text-sm ' + (slot.open ? 'border-line text-ink' : 'border-dashed border-line text-ink-faint line-through');
                        b.textContent = slot.label + (body.class && slot.open ? ' · ' + slot.places + ' left' : '');
                        b.addEventListener('click', () => {
                            grid.querySelectorAll('button').forEach((x) => x.classList.remove('ring-2', 'ring-primary'));
                            b.classList.add('ring-2', 'ring-primary');
                            pick = slot;
                            chosen();
                        });
                        grid.appendChild(b);
                    });
                };

                form.querySelectorAll('[name="service"], [name="staff"]').forEach((i) => i.addEventListener('change', load));
                document.querySelectorAll('[data-day]').forEach((b) => b.addEventListener('click', () => {
                    document.querySelectorAll('[data-day]').forEach((x) => x.classList.remove('bg-primary', 'text-on-primary'));
                    b.classList.add('bg-primary', 'text-on-primary');
                    day = b.dataset.day;
                    load();
                }));

                submit.addEventListener('click', async () => {
                    submit.disabled = true;
                    const service = services[field('service')];
                    const payload = { service: service.id, date: day, time: pick.time, staff: service.class ? '' : field('staff'), name: field('name'),
                        phone: field('phone'), company: field('company'), issued: {{ $issued }}, signature: @json($signature) };
                    const url = pick.open ? @json(route('booking.book', $token)) : @json(route('booking.join', $token));
                    const body = await hokPost(url, payload);
                    hokSay(body.message, body.ok);
                    if (body.ok) {
                        form.remove();
                        if (body.link) { const a = document.createElement('a'); a.href = body.link; a.className = 'ml-1 text-link'; a.textContent = 'Keep this link';
                            document.querySelector('[data-message]').appendChild(a); }
                    } else { submit.disabled = false; if (body.field === 'time') load(); }
                });
            })();
        </script>
    @endif
@endsection
