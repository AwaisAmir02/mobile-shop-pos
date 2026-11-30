<?php

namespace App\Actions;

use App\Enums\FoodOrderStatus;
use App\Enums\ReservationStatus;
use App\Models\Customer;
use App\Models\CustomerDeposit;
use App\Models\DiningTable;
use App\Models\FoodOrder;
use App\Models\Shop;
use App\Models\TableReservation;
use App\Support\BatchExpiry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Table reservations (Food group P2), entered by staff. A booking holds a
 * table for its time (shops.reservation_minutes by default); two bookings
 * can't overlap on one table, the Appointments clash check keyed to the table
 * instead of a staff member, under a lock so two people can't book the same
 * slot at once. Seating the party opens the table's food order. A deposit is
 * optional and off unless the shop switches it on (shops.reservation_deposits):
 * a no-show forfeits it, a cancellation leaves it the customer's.
 */
class TableReservations
{
    /** @param  array{dining_table_id?: mixed, customer_id?: mixed, name?: ?string, phone?: ?string, party_size?: mixed, starts_at?: ?string, duration_minutes?: mixed, note?: ?string, deposit?: mixed, payment_method?: ?string, shop_account_id?: mixed}  $data */
    public static function book(Shop $shop, array $data, ?int $userId): TableReservation
    {
        $party = (int) ($data['party_size'] ?? 0);
        $starts = filled($data['starts_at'] ?? null) ? Carbon::parse($data['starts_at'], \App\Services\Billing\Entitlements::TIMEZONE)->utc() : null;
        $minutes = (int) ($data['duration_minutes'] ?? 0) ?: (int) $shop->reservation_minutes;

        if ($party < 1 || $party > 99) {
            throw ValidationException::withMessages(['partySize' => 'How many are coming? 1 to 99.']);
        }

        if ($starts === null || $starts->lessThan(now()->subMinutes(5))) {
            throw ValidationException::withMessages(['startsAt' => 'Enter when they are coming, from now on.']);
        }

        if ($minutes < 15 || $minutes > 600) {
            throw ValidationException::withMessages(['duration' => 'Hold the table 15 minutes to 10 hours.']);
        }

        $customer = self::customer($shop, $data);
        $deposit = round((float) ($data['deposit'] ?? 0), 2);

        if ($deposit > 0 && ! $shop->reservation_deposits) {
            throw ValidationException::withMessages(['deposit' => 'Booking deposits are off on Food Setup.']);
        }

        return DB::transaction(function () use ($shop, $data, $party, $starts, $minutes, $customer, $deposit, $userId) {
            $table = filled($data['dining_table_id'] ?? null)
                ? DiningTable::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->lockForUpdate()->find((int) $data['dining_table_id'])
                : self::suggest($shop->id, $party, $starts, $minutes);

            if ($table === null) {
                throw ValidationException::withMessages(['tableId' => filled($data['dining_table_id'] ?? null) ? 'Choose one of your tables.' : 'No table that seats '.$party.' is free then.']);
            }

            self::assertFree($table, $starts, $minutes);

            $reservation = TableReservation::create([
                'shop_id' => $shop->id,
                'branch_id' => $table->branch_id,
                'dining_table_id' => $table->id,
                'customer_id' => $customer?->id,
                'name' => mb_substr(trim((string) ($data['name'] ?? '')) ?: (string) $customer?->name, 0, 100) ?: 'Guest',
                'party_size' => $party,
                'starts_at' => $starts,
                'duration_minutes' => $minutes,
                'status' => ReservationStatus::Booked,
                'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 255) : null,
                'user_id' => $userId,
            ]);

            if ($deposit > 0) {
                if ($customer === null) {
                    throw ValidationException::withMessages(['phone' => 'A deposit needs the customer\'s name and mobile.']);
                }

                CustomerDeposits::receive($customer, $deposit, BatchExpiry::today(), $data['payment_method'] ?? 'cash', filled($data['shop_account_id'] ?? null) ? (int) $data['shop_account_id'] : null, $userId, note: 'Table booking', reservation: $reservation);
            }

            return $reservation;
        });
    }

    /** They arrived: the table's order opens with their party, and the booking is seated. */
    public static function seat(TableReservation $reservation, ?int $waiterId, ?int $userId): FoodOrder
    {
        if ($reservation->status !== ReservationStatus::Booked) {
            throw ValidationException::withMessages(['reservation' => 'This booking is '.mb_strtolower($reservation->status->label()).'.']);
        }

        return DB::transaction(function () use ($reservation, $waiterId, $userId) {
            $order = FoodOrders::open($reservation->diningTable->shop, [
                'order_type' => 'dine_in',
                'dining_table_id' => $reservation->dining_table_id,
                'waiter_id' => $waiterId,
                'customer_id' => $reservation->customer_id,
                'guests' => $reservation->party_size,
                'note' => 'Booking: '.$reservation->name,
            ], $userId);
            $reservation->update(['status' => ReservationStatus::Seated, 'food_order_id' => $order->id]);

            return $order;
        });
    }

    /** Nobody came: the table is free again and any deposit is kept. */
    public static function noShow(TableReservation $reservation): void
    {
        self::assertBooked($reservation);

        DB::transaction(function () use ($reservation) {
            foreach (self::deposits($reservation) as $deposit) {
                if ($deposit->remaining() > 0) {
                    CustomerDeposits::forfeit($deposit, BatchExpiry::today());
                }
            }

            $reservation->update(['status' => ReservationStatus::NoShow]);
        });
    }

    /** Called off: the table is free again; any deposit stays the customer's, to refund or use. */
    public static function cancel(TableReservation $reservation): void
    {
        self::assertBooked($reservation);
        $reservation->update(['status' => ReservationStatus::Cancelled]);
    }

    /** The smallest active table that seats the party and is free for the time. */
    public static function suggest(int $shopId, int $party, \DateTimeInterface $starts, int $minutes): ?DiningTable
    {
        return DiningTable::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('seats')->orWhere('seats', '>=', $party))
            ->orderByRaw('seats IS NULL')->orderBy('seats')->orderBy('sort_order')->orderBy('id')
            ->lockForUpdate()->get()
            ->first(fn (DiningTable $table) => self::clash($table, $starts, $minutes) === null);
    }

    /** The booking on this table that overlaps the time, if any. */
    public static function clash(DiningTable $table, \DateTimeInterface $starts, int $minutes, ?int $ignoreId = null): ?TableReservation
    {
        $from = Carbon::instance($starts);
        $to = $from->copy()->addMinutes($minutes);

        return TableReservation::withoutGlobalScopes()->where('dining_table_id', $table->id)
            ->whereIn('status', [ReservationStatus::Booked->value, ReservationStatus::Seated->value])
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('starts_at', '<', $to)
            ->get()
            ->first(fn (TableReservation $other) => $other->endsAt()->greaterThan($from));
    }

    /** Booked and due within the next hours, for the floor: table id => booking. */
    public static function upcoming(int $shopId, int $hours = 2): \Illuminate\Support\Collection
    {
        return TableReservation::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', ReservationStatus::Booked->value)
            ->whereBetween('starts_at', [now()->subHours(1), now()->addHours($hours)])
            ->orderBy('starts_at')->get()->unique('dining_table_id')->keyBy('dining_table_id');
    }

    protected static function assertFree(DiningTable $table, \DateTimeInterface $starts, int $minutes): void
    {
        $other = self::clash($table, $starts, $minutes);

        if ($other !== null) {
            throw ValidationException::withMessages(['tableId' => $table->name.' is booked then ('.$other->name.', '.$other->starts_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('g:i a').').']);
        }

        // Booked for right now while an order is still open at the table.
        if (Carbon::instance($starts)->lessThan(now()->addMinutes(30)) && FoodOrder::withoutGlobalScopes()->where('dining_table_id', $table->id)->where('status', FoodOrderStatus::Open->value)->exists()) {
            throw ValidationException::withMessages(['tableId' => $table->name.' has an open order now.']);
        }
    }

    protected static function customer(Shop $shop, array $data): ?Customer
    {
        if (filled($data['customer_id'] ?? null)) {
            return Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) $data['customer_id'])
                ?? throw ValidationException::withMessages(['customerId' => 'Choose one of your customers.']);
        }

        $phone = trim((string) ($data['phone'] ?? ''));

        if ($phone === '') {
            return null;
        }

        if (! \App\Support\PhoneNumber::isPakistaniMobile($phone)) {
            throw ValidationException::withMessages(['phone' => 'Enter a mobile number like 0300 1234567.']);
        }

        // The same mobile is the same customer.
        $known = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->get()->first(fn (Customer $c) => \App\Support\PhoneNumber::normalize((string) $c->phone) === \App\Support\PhoneNumber::normalize($phone));

        return $known ?? CreateCustomer::handle(trim((string) ($data['name'] ?? '')) ?: 'Guest', $phone);
    }

    /** @return \Illuminate\Support\Collection<int, CustomerDeposit> */
    protected static function deposits(TableReservation $reservation): \Illuminate\Support\Collection
    {
        return CustomerDeposit::withoutGlobalScopes()->where('table_reservation_id', $reservation->id)->where('status', \App\Enums\RecordStatus::Active->value)->get();
    }

    protected static function assertBooked(TableReservation $reservation): void
    {
        if ($reservation->status !== ReservationStatus::Booked) {
            throw ValidationException::withMessages(['reservation' => 'This booking is '.mb_strtolower($reservation->status->label()).'.']);
        }
    }
}
