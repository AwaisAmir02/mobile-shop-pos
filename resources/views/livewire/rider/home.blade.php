<?php

use App\Actions\CodDeposits;
use App\Actions\Pickups;
use App\Enums\ConsignmentStatus;
use App\Enums\DeliveryFailure;
use App\Enums\PickupStatus;
use App\Livewire\Actions\Logout;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Pickup;
use App\Models\RunSheetItem;
use App\Actions\RunSheets;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * My Parcels (Courier group C2): the one screen a rider works from, on their
 * phone. Only their own parcels and pickups. What they do is sent by
 * RiderController, so a dropped connection is retried by the page.
 */
new #[Layout('layouts.rider')] #[Title('My Parcels')] class extends Component
{
    public string $tab = 'deliver';

    public function mount(): void
    {
        abort_if(CourierRider::forUser(Auth::user()) === null, 404);
    }

    public function show(string $tab): void
    {
        $this->tab = in_array($tab, ['deliver', 'pickups', 'done'], true) ? $tab : 'deliver';
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect(route('login', absolute: false));
    }

    public function with(): array
    {
        $rider = CourierRider::forUser(Auth::user()) ?? abort(404);
        $sheet = RunSheets::openFor($rider);

        $out = Consignment::query()->where('courier_rider_id', $rider->id)->whereNotNull('run_sheet_id')->whereIn('status', [ConsignmentStatus::OutForDelivery->value, ConsignmentStatus::Returning->value])->with(['customer'])->orderBy('city_name')->orderBy('id')->get();

        $pickups = Pickup::query()->where('courier_rider_id', $rider->id)->where('status', PickupStatus::Scheduled->value)->where('pickup_date', '<=', BatchExpiry::today())->with('customer')->orderBy('pickup_date')->orderBy('id')->get();

        return [
            'rider' => $rider,
            'shop' => Auth::user()->shop,
            'out' => $out,
            'pickups' => $pickups,
            // Each pickup's own: a reverse pickup's one parcel, or the shipper's booked ones. A rider has a handful a day.
            'booked' => $pickups->mapWithKeys(fn (Pickup $pickup) => [$pickup->id => Pickups::ready($pickup)->get()]),
            'done' => $sheet ? RunSheetItem::query()->where('run_sheet_id', $sheet->id)->whereNotNull('outcome')->with('consignment')->latest('done_at')->get() : collect(),
            'reasons' => DeliveryFailure::cases(),
            'holding' => CodDeposits::heldBy($rider),
            'collect' => round((float) $out->where('status', ConsignmentStatus::OutForDelivery)->sum('cod_amount'), 2),
            'canLeave' => ! Auth::user()->is_rider,
        ];
    }

    public static function wa(string $phone): ?string
    {
        return ($number = PhoneNumber::normalize($phone)) ? 'https://wa.me/'.$number : null;
    }
}; ?>

@php($field = 'block w-full rounded-lg border-line-strong bg-surface text-base text-ink focus:border-link focus:ring-link')
<div class="mx-auto min-h-screen max-w-xl pb-10" data-rider-home>
    <header class="sticky top-0 z-20 border-b border-line bg-surface/95 px-4 py-3 backdrop-blur">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0"><h1 class="truncate text-base font-bold text-ink">{{ $rider->name() }}</h1><p class="truncate text-xs text-ink-faint">{{ $shop->invoiceDisplayName() }}</p></div>
            <div class="flex shrink-0 items-center gap-3 text-sm font-semibold">
                <button type="button" wire:click="$refresh" class="text-link" data-rider-refresh>Refresh</button>
                @if ($canLeave)<a href="{{ route('dashboard') }}" class="text-link">Back to the app</a>@else<button type="button" wire:click="logout" class="text-ink-muted">Sign out</button>@endif
            </div>
        </div>
        <nav class="mt-3 grid grid-cols-3 gap-2" aria-label="My parcels">
            @foreach (['deliver' => 'To deliver ('.$out->count().')', 'pickups' => 'Pickups ('.$pickups->count().')', 'done' => 'Done ('.$done->count().')'] as $key => $label)
                <button type="button" wire:click="show('{{ $key }}')" @class(['rounded-lg px-2 py-2 text-sm font-semibold', 'bg-primary text-on-primary' => $tab === $key, 'bg-surface-sunken text-ink-muted' => $tab !== $key]) @if ($tab === $key) aria-current="true" @endif>{{ $label }}</button>
            @endforeach
        </nav>
    </header>

    <main class="space-y-4 px-4 pt-4">
        @if ($holding > 0)<p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">Cash to hand in at the office: <b class="tabular-nums" data-holding>Rs {{ number_format($holding) }}</b></p>@endif
        @if ($tab === 'deliver')
            @if ($collect > 0)<p class="text-sm text-ink-muted">Cash to collect: <b class="tabular-nums text-ink" data-to-collect>Rs {{ number_format($collect) }}</b></p>@endif

            @forelse ($out as $parcel)
                @php($isReturn = $parcel->status === \App\Enums\ConsignmentStatus::Returning)
                @php($phone = $isReturn ? (string) $parcel->sender_phone : $parcel->receiver_phone)
                @php($address = $isReturn ? ($parcel->customer ? \App\Models\ShipperAccount::of($parcel->customer)->pickup_address : null) : $parcel->receiver_address.', '.$parcel->city_name)
                <article wire:key="out-{{ $parcel->id }}-{{ $parcel->attempts }}" class="rounded-2xl border border-line bg-surface p-4 shadow-soft" x-data="{ open: null }" data-rider-parcel="{{ $parcel->id }}">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-ink-faint">{{ $parcel->tracking_number }}{{ $parcel->pieces > 1 ? ' · '.$parcel->pieces.' pieces' : '' }}</p>
                            <h2 class="text-base font-bold text-ink">{{ $isReturn ? $parcel->sender_name : $parcel->receiver_name }}</h2>
                        </div>
                        @if ($isReturn)<x-ui.badge variant="warning">Return to shipper</x-ui.badge>
                        @else<p class="shrink-0 text-right"><span class="block text-xs text-ink-faint">Collect</span><b class="text-lg tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount) : 'Nothing' }}</b></p>@endif
                    </div>
                    @if ($address)<p class="mt-2 text-sm text-ink">{{ $address }}</p>@endif
                    @if ($parcel->special_instructions)<p class="mt-1 text-sm text-ink-muted">Note: {{ $parcel->special_instructions }}</p>@endif

                    <div class="mt-3 flex flex-wrap gap-4 text-sm font-semibold">
                        @if ($phone)<a href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}" class="text-link">Call {{ $phone }}</a>@endif
                        @if ($wa = $this::wa($phone))<a href="{{ $wa }}" class="text-link" rel="noopener">WhatsApp</a>@endif
                        @if ($address)<a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($address) }}" target="_blank" class="text-link" rel="noopener">Map</a>@endif
                    </div>

                    <div class="mt-4 grid grid-cols-2 gap-2" x-show="open === null">
                        <button type="button" x-on:click="open = 'yes'" class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary">{{ $isReturn ? 'Handed Back' : 'Delivered' }}</button>
                        <button type="button" x-on:click="open = 'no'" class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink">{{ $isReturn ? 'Not Taken' : 'Not Delivered' }}</button>
                    </div>

                    <form x-show="open === 'yes'" x-cloak class="mt-4 space-y-3" x-data="riderStep('{{ route($isReturn ? 'rider.hand-back' : 'rider.deliver', $parcel) }}')"
                        x-on:submit.prevent="send({ received_by: $refs.name.value, code: $refs.code?.value })">
                        <label class="block text-sm font-semibold text-ink">Who took it?<input x-ref="name" type="text" class="mt-1 {{ $field }}" autocomplete="off"></label>
                        @unless ($isReturn)
                            @if ($parcel->otp_required)
                                <div>
                                    <label class="block text-sm font-semibold text-ink">Code from the receiver<input x-ref="code" type="text" inputmode="numeric" maxlength="6" class="mt-1 {{ $field }}" autocomplete="off"></label>
                                    <div x-data="riderStep('{{ route('rider.code', $parcel) }}')" class="mt-1 text-sm">
                                        <button type="button" x-on:click="send()" class="font-semibold text-link">Send the code again</button><span x-text="error" class="ml-2 text-danger"></span>
                                    </div>
                                </div>
                            @endif
                            <div>
                                <label class="block cursor-pointer rounded-lg border border-dashed border-line-strong px-3 py-3 text-center text-sm font-semibold text-link">
                                    <span x-text="photo ? 'Take the photo again' : 'Take a photo'">Take a photo</span>
                                    <input type="file" accept="image/*" capture="environment" class="sr-only" x-on:change="pick($event)">
                                </label>
                                <img x-show="preview" x-bind:src="preview" alt="The photo you took" class="mt-2 max-h-48 rounded-lg">
                                @if ($parcel->codeStandsInForPhoto())<p class="mt-1 text-sm text-ink-muted">The code is enough here. A photo is optional.</p>@endif
                            </div>
                            @if ((float) $parcel->cod_amount > 0)<p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">Take <b class="tabular-nums">Rs {{ number_format((float) $parcel->cod_amount) }}</b> before you hand it over.</p>@endif
                        @endunless
                        <p x-show="error" x-text="error" class="text-sm font-semibold text-danger" role="alert"></p>
                        <p x-show="waiting" class="text-sm font-semibold text-ink" role="status">No connection. Keep this page open: it's sent as soon as you're back online.</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" x-on:click="open = null" x-bind:disabled="busy" class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink disabled:opacity-50">Back</button>
                            <button type="submit" x-bind:disabled="busy" class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary disabled:opacity-50"><span x-text="busy ? 'Saving…' : 'Save'">Save</span></button>
                        </div>
                    </form>

                    <form x-show="open === 'no'" x-cloak class="mt-4 space-y-3" x-data="riderStep('{{ route('rider.fail', $parcel) }}')" x-on:submit.prevent="send({ reason: $refs.reason.value, note: $refs.note.value })">
                        <label class="block text-sm font-semibold text-ink">Why?<select x-ref="reason" class="mt-1 {{ $field }}"><option value="">Choose…</option>@foreach ($reasons as $case)<option value="{{ $case->value }}">{{ $case->label() }}</option>@endforeach</select></label>
                        <label class="block text-sm font-semibold text-ink">Note<input x-ref="note" type="text" class="mt-1 {{ $field }}" placeholder="Optional" autocomplete="off"></label>
                        <p x-show="error" x-text="error" class="text-sm font-semibold text-danger" role="alert"></p>
                        <p x-show="waiting" class="text-sm font-semibold text-ink" role="status">No connection. Keep this page open: it's sent as soon as you're back online.</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" x-on:click="open = null" x-bind:disabled="busy" class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink disabled:opacity-50">Back</button>
                            <button type="submit" x-bind:disabled="busy" class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary disabled:opacity-50"><span x-text="busy ? 'Saving…' : 'Save'">Save</span></button>
                        </div>
                    </form>
                </article>
            @empty
                <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">Nothing to deliver right now. The office gives you parcels, then they show here.</p>
            @endforelse
        @elseif ($tab === 'pickups')
            @forelse ($pickups as $pickup)
                @php($ready = $booked->get($pickup->id, collect()))
                <article wire:key="pickup-{{ $pickup->id }}" class="rounded-2xl border border-line bg-surface p-4 shadow-soft" data-rider-pickup="{{ $pickup->id }}">
                    <h2 class="text-base font-bold text-ink">{{ $pickup->customer?->business_name ?: $pickup->customer?->name }}</h2>
                    @if ($pickup->consignment_id)<p class="text-xs font-semibold text-warning" data-reverse-pickup>Reverse pickup: collect from their buyer, bring it back to them</p>@endif
                    <p class="mt-1 text-sm text-ink">{{ $pickup->address }}</p>
                    <p class="mt-1 text-sm text-ink-muted">{{ collect([$pickup->pickup_date->toDateString() === \App\Support\BatchExpiry::today() ? 'Today' : 'Was due '.$pickup->pickup_date->format('d M'), $pickup->time_window, $pickup->expected_parcels ? 'about '.$pickup->expected_parcels.' parcels' : null])->filter()->implode(' · ') }}</p>
                    @if ($pickup->note)<p class="mt-1 text-sm text-ink-muted">Note: {{ $pickup->note }}</p>@endif
                    <div class="mt-3 flex flex-wrap gap-4 text-sm font-semibold">
                        @if ($pickup->phone)<a href="tel:{{ preg_replace('/[^\d+]/', '', $pickup->phone) }}" class="text-link">Call {{ $pickup->phone }}</a>@endif
                        <a href="https://www.google.com/maps/search/?api=1&query={{ urlencode($pickup->address) }}" target="_blank" class="text-link" rel="noopener">Map</a>
                    </div>
                    <form class="mt-4 space-y-3" x-data="riderStep('{{ route('rider.collect', $pickup) }}')" x-on:submit.prevent="send({ count: $refs.count.value, parcels: [...$el.querySelectorAll('input[data-parcel]:checked')].map((box) => box.value) })">
                        @if ($ready->isNotEmpty())
                            <fieldset class="space-y-2"><legend class="text-sm font-semibold text-ink">Booked by them. Untick any you didn't get.</legend>
                                @foreach ($ready as $parcel)<label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" data-parcel value="{{ $parcel->id }}" checked class="rounded border-line-strong text-link focus:ring-link">{{ $parcel->tracking_number }}, {{ $parcel->receiver_name }}</label>@endforeach
                            </fieldset>
                        @endif
                        <label class="block text-sm font-semibold text-ink">Parcels collected<input x-ref="count" type="number" inputmode="numeric" min="1" value="{{ $ready->count() ?: '' }}" class="mt-1 {{ $field }}"></label>
                        <p x-show="error" x-text="error" class="text-sm font-semibold text-danger" role="alert"></p>
                        <p x-show="waiting" class="text-sm font-semibold text-ink" role="status">No connection. Keep this page open: it's sent as soon as you're back online.</p>
                        <button type="submit" x-bind:disabled="busy" class="w-full rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary disabled:opacity-50"><span x-text="busy ? 'Saving…' : 'Collected'">Collected</span></button>
                    </form>
                </article>
            @empty
                <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">No pickups for you today.</p>
            @endforelse
        @else
            @forelse ($done as $item)
                <article wire:key="done-{{ $item->id }}" class="flex items-start justify-between gap-3 rounded-2xl border border-line bg-surface p-4 shadow-soft">
                    <div class="min-w-0"><p class="text-xs font-semibold text-ink-faint">{{ $item->consignment->tracking_number }}</p><h2 class="text-sm font-bold text-ink">{{ $item->consignment->receiver_name }}</h2>
                        @if ($item->reason)<p class="text-sm text-ink-muted">{{ $item->reason }}</p>@endif
                        @if ($item->outcome === \App\Enums\RunOutcome::Failed && $item->consignment->status === \App\Enums\ConsignmentStatus::Attempted && $item->consignment->run_sheet_id === null)
                            <div x-data="riderStep('{{ route('rider.try-again', $item->consignment) }}')" class="mt-2 text-sm"><button type="button" x-on:click="send()" x-bind:disabled="busy" class="font-semibold text-link">Try Again</button><span x-text="error" class="ml-2 text-danger"></span></div>
                        @endif
                    </div>
                    <x-ui.badge :variant="$item->outcome->badge()">{{ $item->outcome->label() }}</x-ui.badge>
                </article>
            @empty
                <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">Nothing done yet on this run.</p>
            @endforelse
        @endif
    </main>
</div>
