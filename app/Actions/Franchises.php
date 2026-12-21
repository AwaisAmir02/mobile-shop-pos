<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\CourierTool;
use App\Enums\FranchiseEntryType;
use App\Enums\SalePaymentMethod;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\CourierSetting;
use App\Models\Expense;
use App\Models\Franchise;
use App\Models\FranchiseEntry;
use App\Models\Shop;
use App\Services\Billing\Entitlements;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Branches run by their own owners (Courier Network N2). All COD goes to
 * head office, so a franchise never holds a shipper's cash (CodDeposits
 * refuses it); head office pays the franchise its share afterwards (owner,
 * 2026-12-21).
 *
 * The share is of the delivery charge and fuel, without the COD fee or sales
 * tax (owner, 2026-12-21): one part to the branch that booked it, one to the
 * branch that delivered it, and both to a branch that did both. It is earned
 * when the parcel is delivered, by the terms of that day, and goes again if
 * the parcel is reopened. A returned parcel earns the booking part of its
 * return charge, which never has a COD fee in it.
 *
 * In the ledger it is a cost and a debt from the day it is earned
 * (FranchiseEntryBuilder); paying it only settles the debt (ExpenseBuilder).
 */
class Franchises
{
    /** Terms are kept with each share as it is earned, so changing them never touches the past. */
    public static function save(Branch $branch, array $data): Franchise
    {
        CourierNetwork::assertHeadOffice($branch->shop_id, 'branch_id');
        $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
        $errors = [];

        if ($branch->is_main) {
            $errors['branch_id'] = 'Head office can\'t be a franchise.';
        } elseif ($branch->isArchived()) {
            $errors['branch_id'] = 'This branch is archived.';
        } elseif ((int) CourierSetting::of($branch->shop_id)->partner_cod_branch_id === $branch->id) {
            $errors['branch_id'] = 'Leopards and PostEx pay their COD to this branch, and a franchise never holds COD. Choose another branch for it in Courier Setup first.';
        }

        if ($text('owner_name', 120) === null) {
            $errors['owner_name'] = 'Who runs it?';
        }

        $amounts = [];

        foreach (['booking_percent' => 100, 'delivery_percent' => 100, 'delivery_fee' => 100000] as $key => $max) {
            $value = filled($data[$key] ?? null) ? $data[$key] : 0;

            if (! is_numeric($value) || (float) $value < 0 || (float) $value > $max) {
                $errors[$key] = $max === 100 ? 'Enter 0 to 100.' : 'Enter an amount, or 0.';
            } else {
                $amounts[$key] = round((float) $value, 2);
            }
        }

        if (($amounts['booking_percent'] ?? 0) + ($amounts['delivery_percent'] ?? 0) > 100) {
            $errors['delivery_percent'] = 'The two shares together can\'t be more than 100%.';
        } elseif (! array_filter($amounts) && ! array_intersect_key($errors, ['booking_percent' => 1, 'delivery_percent' => 1, 'delivery_fee' => 1])) {
            $errors['booking_percent'] = 'Give them a share of something.';
        }

        $started = (string) (filled($data['started_on'] ?? null) ? $data['started_on'] : BatchExpiry::today());

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $started)) {
            $errors['started_on'] = 'Choose a date.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return Franchise::withoutGlobalScopes()->updateOrCreate(['branch_id' => $branch->id], $amounts + [
            'shop_id' => $branch->shop_id, 'owner_name' => $text('owner_name', 120), 'owner_phone' => $text('owner_phone', 50), 'owner_cnic' => $text('owner_cnic', 20),
            'payout_details' => $text('payout_details', 255), 'started_on' => $started, 'ended_on' => null,
        ]);
    }

    /** The branch is the courier's own again after today. Its account stays, to be settled. */
    public static function end(Franchise $franchise): void
    {
        CourierNetwork::assertHeadOffice($franchise->shop_id, 'franchise');
        $franchise->update(['ended_on' => max(BatchExpiry::today(), $franchise->started_on->toDateString())]);
    }

    public static function usedBy(int $shopId): bool
    {
        return Shop::find($shopId)?->usesTool(CourierTool::Franchises) ?? false;
    }

    /** The franchise running this branch today, or null for the courier's own. */
    public static function runningAt(int $shopId, ?int $branchId): ?Franchise
    {
        return $branchId === null || ! self::usedBy($shopId) ? null : Franchise::withoutGlobalScopes()->where('shop_id', $shopId)->where('branch_id', $branchId)->running()->first();
    }

    /** Called as a parcel is delivered or handed back, inside that transaction, once its charge is set. */
    public static function earn(Consignment $parcel, ?int $userId): void
    {
        $charge = self::shareBase($parcel);

        if ($charge <= 0 || ! self::usedBy($parcel->shop_id)) {
            return;
        }

        $delivered = $parcel->status === ConsignmentStatus::Delivered;
        // A partner courier delivered it: nobody here earns that part.
        $deliveredBy = $delivered && $parcel->forwarded_to === null ? ($parcel->current_branch_id ?? $parcel->branch_id) : null;
        $franchises = Franchise::withoutGlobalScopes()->where('shop_id', $parcel->shop_id)->whereIn('branch_id', array_filter([$parcel->branch_id, $deliveredBy]))->get()->keyBy('branch_id');

        if ($franchises->isEmpty()) {
            return;
        }

        $today = BatchExpiry::today();
        $booked = $parcel->created_at->copy()->timezone(Entitlements::TIMEZONE)->toDateString();
        $booking = $franchises->get($parcel->branch_id);
        $delivery = $deliveredBy === null ? null : $franchises->get($deliveredBy);

        if ($booking !== null && $booking->isRunningOn($booked)) {
            self::share($booking, $parcel, FranchiseEntryType::Booking, $charge, round($charge * (float) $booking->booking_percent / 100, 2), $today, $userId);
        }

        if ($delivery !== null && $delivery->isRunningOn($today)) {
            self::share($delivery, $parcel, FranchiseEntryType::Delivery, $charge, round($charge * (float) $delivery->delivery_percent / 100 + (float) $delivery->delivery_fee, 2), $today, $userId);
        }
    }

    /** What the shares are a percent of: the charge less its COD fee. A walk-in is never charged one. */
    public static function shareBase(Consignment $parcel): float
    {
        $fee = $parcel->status === ConsignmentStatus::Delivered && ! $parcel->isWalkIn() ? (float) $parcel->cod_fee : 0.0;

        return max(0.0, round((float) $parcel->charged_amount - $fee, 2));
    }

    /** The parcel was reopened, so nobody earned anything on it yet. One by one: the ledger watches each entry. */
    public static function takeBack(Consignment $parcel, ?int $userId): void
    {
        FranchiseEntry::withoutGlobalScopes()->where('consignment_id', $parcel->id)->whereNull('cancelled_at')->get()
            ->each(fn (FranchiseEntry $entry) => $entry->update(['cancelled_at' => now(), 'cancelled_by' => $userId]));
    }

    /**
     * Head office pays them. On the Expenses screen and in Cash & Balances
     * it is an expense on the day it is paid, which only changes through
     * here; the ledger already counted the cost when it was earned.
     *
     * @param  array{amount: mixed, date?: ?string, note?: ?string}  $data
     * @param  array{0: ?string, 1: ?int}  $from
     */
    public static function pay(Franchise $franchise, array $data, array $from, ?int $userId): FranchiseEntry
    {
        CourierNetwork::assertHeadOffice($franchise->shop_id, 'amount');
        [$amount, $date, $note] = self::checked($data);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Enter what you are paying them.']);
        }

        return DB::transaction(function () use ($franchise, $amount, $date, $note, $from, $userId) {
            $franchise = Franchise::withoutGlobalScopes()->whereKey($franchise->id)->lockForUpdate()->firstOrFail();

            if ($amount > ($owed = $franchise->balance())) {
                throw ValidationException::withMessages(['amount' => $owed > 0 ? 'That is more than they are owed, Rs '.number_format($owed, 2).'.' : 'They aren\'t owed anything.']);
            }

            $paidFrom = SalePaymentMethod::paymentAttributes($from[0], $from[1], $franchise->shop_id, $amount);

            if ($paidFrom['payment_method'] === null) {
                throw ValidationException::withMessages(['paidFrom' => 'Choose where the money comes from: cash or one of your accounts.']);
            }

            CourierNetwork::assertOfficeAccount($franchise->shop_id, $paidFrom['shop_account_id']);
            $expense = Expense::create($paidFrom + [
                'shop_id' => $franchise->shop_id, 'branch_id' => CourierNetwork::headOfficeId($franchise->shop_id), 'user_id' => $userId, 'franchise_id' => $franchise->id,
                'description' => 'Franchise share, '.$franchise->branch->name.' ('.$franchise->owner_name.')', 'amount' => $amount, 'expense_date' => $date,
            ]);

            return $franchise->entries()->create(['shop_id' => $franchise->shop_id, 'type' => FranchiseEntryType::Payment, 'entry_date' => $date, 'amount' => -$amount, 'note' => $note, 'expense_id' => $expense->id, 'user_id' => $userId]);
        });
    }

    /** What they owe for something else, or are owed for it: a lost parcel, stationery, a bonus. No money moves. */
    public static function adjust(Franchise $franchise, array $data, ?int $userId): FranchiseEntry
    {
        CourierNetwork::assertHeadOffice($franchise->shop_id, 'amount');
        [$amount, $date, $note] = self::checked($data);

        if ($amount == 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount, with a minus to take it off.']);
        }

        if ($note === null) {
            throw ValidationException::withMessages(['note' => 'Say what it is for. The franchise sees this.']);
        }

        return $franchise->entries()->create(['shop_id' => $franchise->shop_id, 'type' => FranchiseEntryType::Adjustment, 'entry_date' => $date, 'amount' => $amount, 'note' => $note, 'user_id' => $userId]);
    }

    /** A payment or correction entered by mistake. A parcel's share goes only with the parcel. */
    public static function cancelEntry(FranchiseEntry $entry, ?int $userId): void
    {
        CourierNetwork::assertHeadOffice($entry->shop_id, 'entry');

        DB::transaction(function () use ($entry, $userId) {
            $entry = FranchiseEntry::withoutGlobalScopes()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->isCancelled() || $entry->type->isShare()) {
                throw ValidationException::withMessages(['entry' => $entry->isCancelled() ? 'This is already cancelled.' : 'This was earned on a parcel. Open the parcel instead.']);
            }

            if ($entry->expense !== null && ! $entry->expense->isCancelled()) {
                CancelExpense::handle($entry->expense, $userId, 'Franchise payment cancelled', fromOwner: true);
            }

            $entry->update(['cancelled_at' => now(), 'cancelled_by' => $userId]);
        });
    }

    protected static function share(Franchise $franchise, Consignment $parcel, FranchiseEntryType $type, float $base, float $amount, string $date, ?int $userId): void
    {
        if ($amount > 0) {
            $franchise->entries()->create(['shop_id' => $franchise->shop_id, 'consignment_id' => $parcel->id, 'type' => $type, 'entry_date' => $date, 'base_amount' => $base, 'amount' => $amount, 'user_id' => $userId]);
        }
    }

    /** @return array{0: float, 1: string, 2: ?string} amount, date, note */
    protected static function checked(array $data): array
    {
        $amount = $data['amount'] ?? null;
        $date = (string) (filled($data['date'] ?? null) ? $data['date'] : BatchExpiry::today());

        if (! is_numeric($amount) || abs((float) $amount) > 99999999) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today()) {
            throw ValidationException::withMessages(['date' => 'Today or earlier.']);
        }

        return [round((float) $amount, 2), $date, filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 255) : null];
    }
}
