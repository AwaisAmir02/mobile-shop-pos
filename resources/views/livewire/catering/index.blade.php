<?php

use App\Actions\CateringEvents;
use App\Enums\CateringStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CateringEvent;
use App\Models\Customer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Catering (Food group P2): the event calendar, month by month, and New
 * Enquiry. Each event is quoted, confirmed and billed on its own page
 * (catering.show).
 */
new #[Layout('layouts.app')] #[Title('Catering')] class extends Component
{
    use Toasts;

    #[Url(as: 'month', except: '')]
    public string $month = '';

    public string $customerId = '';
    public string $newName = '';
    public string $newPhone = '';
    public string $title = '';
    public string $eventDate = '';
    public string $eventTime = '';
    public string $venue = '';
    public string $guestsExpected = '';

    public function mount(): void
    {
        $this->month = $this->month ?: now(\App\Services\Billing\Entitlements::TIMEZONE)->format('Y-m');
    }

    public function newEnquiry(): void
    {
        $this->reset('customerId', 'newName', 'newPhone', 'title', 'eventDate', 'eventTime', 'venue', 'guestsExpected');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'catering-enquiry');
    }

    public function save(): void
    {
        try {
            $event = CateringEvents::save(Auth::user()->shop, [
                'customer_id' => $this->customerId, 'new_name' => $this->newName, 'new_phone' => $this->newPhone, 'title' => $this->title,
                'event_date' => $this->eventDate, 'event_time' => $this->eventTime, 'venue' => $this->venue, 'guests_expected' => $this->guestsExpected,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->redirectRoute('catering.show', $event, navigate: true);
    }

    public function with(): array
    {
        $first = \Carbon\Carbon::parse($this->month.'-01');

        return [
            'events' => CateringEvent::query()->with('customer')->whereBetween('event_date', [$first->toDateString(), $first->copy()->endOfMonth()->toDateString()])->orderBy('event_date')->orderBy('event_time')->get()->groupBy(fn ($e) => $e->event_date->toDateString()),
            'label' => $first->format('F Y'),
            'prev' => $first->copy()->subMonth()->format('Y-m'),
            'next' => $first->copy()->addMonth()->format('Y-m'),
            'customers' => Customer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'phone']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Events quoted per head, confirmed with a deposit, billed on the final headcount">Catering</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <div class="flex items-center gap-2 text-sm">
            <button type="button" wire:click="$set('month', '{{ $prev }}')" class="rounded-full border border-line px-3 py-1 text-ink-muted" aria-label="Previous month">‹</button>
            <span class="font-semibold text-ink" data-month>{{ $label }}</span>
            <button type="button" wire:click="$set('month', '{{ $next }}')" class="rounded-full border border-line px-3 py-1 text-ink-muted" aria-label="Next month">›</button>
        </div>
        <x-ui.button wire:click="newEnquiry" data-new-enquiry>New Enquiry</x-ui.button>
    </div>

    @if ($events->isEmpty())
        <x-ui.empty-state title="No events this month" description="Add an enquiry with the date, venue and expected guests, then quote it." />
    @else
        <div class="space-y-4" data-calendar>
            @foreach ($events as $date => $day)
                <section wire:key="day-{{ $date }}">
                    <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ \Carbon\Carbon::parse($date)->format('l d M') }}</h2>
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($day as $event)
                            <a href="{{ route('catering.show', $event) }}" wire:navigate class="block rounded-2xl border border-line bg-surface px-4 py-3 shadow-soft hover:border-line-strong" data-event="{{ $event->id }}">
                                <span class="flex items-center justify-between gap-2"><span class="font-semibold text-ink">{{ $event->title }}</span><x-ui.badge :variant="match ($event->status) { \App\Enums\CateringStatus::Confirmed => 'success', \App\Enums\CateringStatus::Billed => 'brand', \App\Enums\CateringStatus::Cancelled => 'neutral', default => 'warning' }">{{ $event->status->label() }}</x-ui.badge></span>
                                <span class="block text-xs text-ink-muted">{{ $event->reference() }} · {{ $event->customer?->name }} · {{ $event->guests_final ?? $event->guests_guaranteed ?? $event->guests_expected }} guests</span>
                                @if ($event->venue)
                                    <span class="block text-xs text-ink-faint">{{ $event->venue }}{{ $event->event_time ? ' · '.\Carbon\Carbon::parse($event->event_time)->format('g:i a') : '' }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="catering-enquiry" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">New catering enquiry</h2>
            <x-ui.field label="Customer" name="customerId" for="eventCustomer">
                <select wire:model.live="customerId" id="eventCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">New customer…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($customerId === '')
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Name" name="newName" for="eventNewName"><x-ui.input wire:model="newName" id="eventNewName" /></x-ui.field>
                    <x-ui.field label="Mobile" name="newPhone" for="eventNewPhone"><x-ui.input wire:model="newPhone" id="eventNewPhone" inputmode="tel" /></x-ui.field>
                </div>
            @endif
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Event" name="title" for="eventTitle"><x-ui.input wire:model="title" id="eventTitle" placeholder="Walima, office lunch" /></x-ui.field>
                <x-ui.field label="Guests expected" name="guestsExpected" for="eventGuests"><x-ui.input wire:model="guestsExpected" id="eventGuests" type="number" min="1" /></x-ui.field>
                <x-ui.field label="Date" name="eventDate" for="eventDate"><x-ui.input wire:model="eventDate" id="eventDate" type="date" /></x-ui.field>
                <x-ui.field label="Time" name="eventTime" for="eventTime" help="Optional"><x-ui.input wire:model="eventTime" id="eventTime" type="time" /></x-ui.field>
            </div>
            <x-ui.field label="Venue or address" name="venue" for="eventVenue" help="Optional"><x-ui.input wire:model="venue" id="eventVenue" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-enquiry' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
