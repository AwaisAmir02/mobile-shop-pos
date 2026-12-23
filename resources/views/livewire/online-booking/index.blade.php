<?php

use App\Actions\Waitlist;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\WaitlistStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Appointment;
use App\Models\WaitlistEntry;
use App\Support\BookingSettings;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Online Booking (salon, gym and trainer): who is waiting for a full time,
 * who has been offered a freed place, and the bookings customers made on the
 * public page. An offer WhatsApp couldn't deliver can be sent by hand here.
 */
new #[Layout('layouts.app')] #[Title('Online Booking')] class extends Component
{
    use Toasts;

    public const LIST_LIMIT = 100;

    public function remove(int $id): void
    {
        Waitlist::remove(WaitlistEntry::findOrFail($id));
        $this->toastSuccess('Taken off the waitlist.');
    }

    public function resend(int $id): void
    {
        $entry = WaitlistEntry::findOrFail($id);

        if (! $entry->holdsPlace()) {
            $this->toastError('This offer has ended.');

            return;
        }

        $entry->forceFill(['notify_error' => null])->save();
        Waitlist::notify($entry->refresh());
        $entry->refresh()->notify_error === null ? $this->toastSuccess('Sent on WhatsApp.') : $this->toastError('WhatsApp could not send it: '.$entry->notify_error);
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return [
            'pageOn' => (bool) $shop->online_booking_enabled,
            'pageUrl' => $shop->booking_token ? BookingSettings::pageUrl($shop) : null,
            'shopName' => $shop->invoiceDisplayName(),
            'entries' => WaitlistEntry::query()->with(['serviceItem', 'employee'])->whereIn('status', WaitlistStatus::activeValues())
                ->where('starts_at', '>', now())->orderBy('starts_at')->orderBy('id')->limit(self::LIST_LIMIT)->get(),
            'online' => Appointment::query()->with(['customer', 'services'])->where('source', AppointmentSource::Online->value)
                ->where('starts_at', '>=', now()->startOfDay())->orderBy('starts_at')->limit(self::LIST_LIMIT)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Customers book themselves on your page; a full time can be waitlisted">Online Booking</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="online-booking" label="Online booking sections" />

    <div class="space-y-6">
        @if (! $pageOn)
            <x-ui.alert variant="warning" data-booking-off>Your booking page is off. Turn it on, and choose which services can be booked, under Booking Page.</x-ui.alert>
        @elseif ($pageUrl)
            <x-ui.card data-booking-link>
                <p class="text-sm text-ink-muted">Your booking page. Share it on WhatsApp, Instagram or your website.</p>
                <div class="mt-2 flex flex-wrap items-center gap-2" x-data>
                    <code class="break-all rounded-lg bg-surface-sunken px-3 py-1.5 text-sm text-ink">{{ $pageUrl }}</code>
                    <x-ui.button size="sm" variant="secondary" data-url="{{ $pageUrl }}" x-on:click="navigator.clipboard.writeText($el.dataset.url)">Copy</x-ui.button>
                    <a href="{{ $pageUrl }}" target="_blank" rel="noopener" class="text-sm font-semibold text-link hover:underline">Open</a>
                </div>
            </x-ui.card>
        @endif

        <x-ui.card title="Waitlist" :padding="false" data-waitlist
            description="When a booking is cancelled or moved, the first person waiting for that time is offered the place on WhatsApp and it is held for them for a while.">
            @if ($entries->isEmpty())
                <p class="px-5 py-8 text-center text-sm text-ink-faint">Nobody is waiting.</p>
            @else
                <x-ui.table :headers="['Who', 'For', 'Status', '']">
                    @foreach ($entries as $entry)
                        @php
                            $wa = 'https://wa.me/'.ltrim((string) PhoneNumber::normalize($entry->phone), '+')
                                .'?text='.rawurlencode(Waitlist::messageText($entry, $shopName));
                        @endphp
                        <tr wire:key="wait-{{ $entry->id }}" data-waitlist-entry="{{ $entry->id }}">
                            <td class="px-4 py-2.5 text-sm"><p class="font-semibold text-ink">{{ $entry->name }}</p><p class="text-ink-muted">{{ $entry->phone }}</p></td>
                            <td class="px-4 py-2.5 text-sm text-ink-muted">
                                {{ $entry->serviceItem?->name }} · {{ Waitlist::when($entry) }}{{ $entry->employee ? ' · '.$entry->employee->name : '' }}
                            </td>
                            <td class="px-4 py-2.5 text-sm">
                                @if ($entry->status === WaitlistStatus::Offered)
                                    <x-ui.badge variant="success">Offered until
                                        {{ $entry->offer_expires_at?->copy()->timezone(BookingSettings::TIMEZONE)->format('g:i A') }}</x-ui.badge>
                                    @if ($entry->notify_error)
                                        <p class="mt-1 text-xs text-danger" data-notify-error>Not sent: {{ $entry->notify_error }}</p>
                                    @endif
                                @else
                                    <x-ui.badge>Waiting</x-ui.badge>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @if ($entry->holdsPlace())
                                        <a href="{{ $wa }}" target="_blank" rel="noopener" class="text-sm font-semibold text-link hover:underline" data-send-by-hand>Send on WhatsApp</a>
                                        @if ($entry->notify_error)
                                            <x-ui.button size="sm" variant="secondary" wire:click="resend({{ $entry->id }})">Try again</x-ui.button>
                                        @endif
                                    @endif
                                    <x-ui.button size="sm" variant="secondary" wire:click="remove({{ $entry->id }})"
                                        wire:confirm="Take {{ $entry->name }} off the waitlist?">Remove</x-ui.button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>

        <x-ui.card title="Booked online" :padding="false" data-online-bookings
            description="Coming bookings customers made themselves. They are on the appointments calendar too.">
            @if ($online->isEmpty())
                <p class="px-5 py-8 text-center text-sm text-ink-faint">No online bookings coming up.</p>
            @else
                <x-ui.table :headers="['When', 'Who', 'Services', 'Status']">
                    @foreach ($online as $appointment)
                        <tr wire:key="online-{{ $appointment->id }}">
                            <td class="px-4 py-2.5 text-sm text-ink">{{ $appointment->starts_at->copy()->timezone(BookingSettings::TIMEZONE)->format('D d M, g:i A') }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink">{{ $appointment->whoName() }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $appointment->servicesLabel() }}</td>
                            <td class="px-4 py-2.5 text-sm">
                                <x-ui.badge :variant="$appointment->status === AppointmentStatus::Cancelled ? 'danger' : 'neutral'">{{ $appointment->status->label() }}</x-ui.badge>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    </div>
</div>
