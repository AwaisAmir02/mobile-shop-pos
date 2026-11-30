<?php

use App\Actions\TableReservations;
use App\Enums\ReservationStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\ShopAccount;
use App\Models\TableReservation;
use App\Services\Billing\Entitlements;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Reservations (Food group P2): the day's table bookings, entered by staff.
 * Book (a table is suggested if none is chosen; two bookings never overlap on
 * one table), Seat (opens the table's order), No-show (any deposit is kept)
 * and Cancel. A reminder goes by WhatsApp a few hours before, or by hand.
 */
new #[Layout('layouts.app')] #[Title('Reservations')] class extends Component
{
    use Toasts;

    #[Url(as: 'date', except: '')]
    public string $date = '';

    public string $name = '';
    public string $phone = '';
    public string $partySize = '2';
    public string $startsAt = '';
    public string $tableId = '';
    public string $note = '';
    public string $deposit = '';
    public string $depositMethod = 'cash';
    public string $seatWaiter = '';

    public function mount(): void
    {
        $this->date = $this->date ?: now(Entitlements::TIMEZONE)->toDateString();
    }

    public function newBooking(): void
    {
        $this->reset('name', 'phone', 'tableId', 'note', 'deposit');
        $this->partySize = '2';
        $this->startsAt = $this->date.'T20:00';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'reservation-form');
    }

    public function book(): void
    {
        try {
            TableReservations::book(Auth::user()->shop, [
                'name' => $this->name, 'phone' => $this->phone, 'party_size' => $this->partySize, 'starts_at' => $this->startsAt,
                'dining_table_id' => $this->tableId, 'note' => $this->note, 'deposit' => $this->deposit,
                'payment_method' => is_numeric($this->depositMethod) ? 'account' : 'cash', 'shop_account_id' => is_numeric($this->depositMethod) ? (int) $this->depositMethod : null,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'reservation-form');
        $this->toastSuccess('Booked.');
    }

    public function seat(int $id): void
    {
        try {
            $order = TableReservations::seat(TableReservation::findOrFail($id), filled($this->seatWaiter) ? (int) $this->seatWaiter : null, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('food-orders.show', $order, navigate: true);
    }

    public function noShow(int $id): void
    {
        $this->attempt(fn () => TableReservations::noShow(TableReservation::findOrFail($id)), 'Marked as a no-show. The table is free.');
    }

    public function cancelBooking(int $id): void
    {
        $this->attempt(fn () => TableReservations::cancel(TableReservation::findOrFail($id)), 'Cancelled. Any deposit stays with the customer.');
    }

    protected function attempt(callable $action, string $done): void
    {
        try {
            $action();
            $this->toastSuccess($done);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $day = \Carbon\Carbon::parse($this->date, Entitlements::TIMEZONE);

        return [
            'shop' => $shop,
            'bookings' => TableReservation::query()->with(['diningTable', 'customer'])->whereBetween('starts_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])->orderBy('starts_at')->get(),
            'tables' => DiningTable::query()->where('is_active', true)->orderBy('name')->get(),
            'staff' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Table bookings for the day: seat them, or mark a no-show">Reservations</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-end justify-between gap-2" data-page-actions>
        <x-ui.field label="Day" name="date" for="bookingDay"><x-ui.input wire:model.live="date" id="bookingDay" type="date" /></x-ui.field>
        <x-ui.button wire:click="newBooking" data-new-booking>New Booking</x-ui.button>
    </div>

    @if ($bookings->isEmpty())
        <x-ui.empty-state title="No bookings this day" description="Book a table with the party's name, mobile, size and time." />
    @else
        <x-ui.table :headers="['Time', 'Table', 'Party', 'Status', '']" data-bookings>
            @foreach ($bookings as $booking)
                <tr wire:key="booking-{{ $booking->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $booking->starts_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('g:i a') }}<span class="block text-xs font-normal text-ink-faint">until {{ $booking->endsAt()->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('g:i a') }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $booking->diningTable?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $booking->name }} · {{ $booking->party_size }}<span class="block text-xs text-ink-faint">{{ $booking->customer?->phone }}{{ $booking->note ? ' · '.$booking->note : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm">
                        <x-ui.badge :variant="$booking->isLate((int) $shop->reservation_hold_minutes) ? 'warning' : ($booking->status === \App\Enums\ReservationStatus::Booked ? 'info' : 'neutral')">{{ $booking->isLate((int) $shop->reservation_hold_minutes) ? 'Late' : $booking->status->label() }}</x-ui.badge>
                    </td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        @if ($booking->status === \App\Enums\ReservationStatus::Booked)
                            <x-ui.button size="sm" wire:click="seat({{ $booking->id }})" data-seat="{{ $booking->id }}">Seat</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="noShow({{ $booking->id }})" confirm="Mark {{ $booking->name }} as a no-show?">No-show</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="cancelBooking({{ $booking->id }})" confirm="Cancel this booking?">Cancel</x-ui.button>
                            @if ($booking->customer?->phone)
                                <a href="https://wa.me/{{ ltrim((string) \App\Support\PhoneNumber::normalize($booking->customer->phone), '+') }}?text={{ rawurlencode('Hi '.$booking->name.', a reminder of your booking at '.$shop->invoiceDisplayName().' on '.$booking->starts_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('D d M \a\t g:i A').' for '.$booking->partyLabel().'.') }}" target="_blank" rel="noopener" class="ml-1 text-xs font-semibold text-link">Remind</a>
                            @endif
                        @elseif ($booking->food_order_id)
                            <a href="{{ route('food-orders.show', $booking->food_order_id) }}" wire:navigate class="text-xs font-semibold text-link">Order</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-3 max-w-xs">
            <x-ui.field label="Seat with waiter" name="seatWaiter" for="seatWaiter">
                <select wire:model="seatWaiter" id="seatWaiter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                    <option value="">Nobody chosen</option>
                    @foreach ($staff as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                </select>
            </x-ui.field>
        </div>
    @endif

    <x-ui.modal name="reservation-form" max-width="lg">
        <form wire:submit="book" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">New booking</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Name" name="name" for="bookingName"><x-ui.input wire:model="name" id="bookingName" /></x-ui.field>
                <x-ui.field label="Mobile" name="phone" for="bookingPhone" help="For the WhatsApp reminder"><x-ui.input wire:model="phone" id="bookingPhone" inputmode="tel" /></x-ui.field>
                <x-ui.field label="Guests" name="partySize" for="bookingParty"><x-ui.input wire:model="partySize" id="bookingParty" type="number" min="1" max="99" /></x-ui.field>
                <x-ui.field label="When" name="startsAt" for="bookingWhen"><x-ui.input wire:model="startsAt" id="bookingWhen" type="datetime-local" /></x-ui.field>
                <x-ui.field label="Table" name="tableId" for="bookingTable" help="Blank: the smallest free table that fits">
                    <select wire:model="tableId" id="bookingTable" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                        <option value="">Suggest one</option>
                        @foreach ($tables as $table)<option value="{{ $table->id }}">{{ $table->name }}{{ $table->seats ? ' · '.$table->seats.' seats' : '' }}</option>@endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Note" name="note" for="bookingNote" help="Optional"><x-ui.input wire:model="note" id="bookingNote" placeholder="Birthday, high chair" /></x-ui.field>
            </div>
            @if ($shop->reservation_deposits)
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Deposit (Rs)" name="deposit" for="bookingDeposit" help="Kept on a no-show"><x-ui.input wire:model="deposit" id="bookingDeposit" type="number" min="0" step="1" /></x-ui.field>
                    <x-ui.field label="Paid by" name="depositMethod" for="bookingDepositMethod">
                        <select wire:model="depositMethod" id="bookingDepositMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                            <option value="cash">Cash</option>
                            @foreach ($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach
                        </select>
                    </x-ui.field>
                </div>
            @endif
            <x-ui.error :messages="$errors->get('duration')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'reservation-form' })">Cancel</x-ui.button><x-ui.button type="submit">Book</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
