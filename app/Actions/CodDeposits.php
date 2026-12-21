<?php

namespace App\Actions;

use App\Enums\AdvanceType;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Enums\RecordStatus;
use App\Enums\SalePaymentMethod;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\Expense;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * COD reaching the office (Courier group C3). The cash of a delivered parcel
 * is the shipper's, never the courier's: from the door until the payout it
 * is only held for them (ShipperPayouts).
 *
 * A rider holds the cash of every parcel they delivered until it is on a
 * deposit. Short on the day, the difference is an advance against them
 * (Employee advances: repaid, taken from pay, or written off), and the
 * shipper is still owed in full. In Cash & Balances and the ledger the
 * deposit brings in all of it and the advance takes the shortage back out,
 * so the drawer moves by what was counted.
 */
class CodDeposits
{
    /** Delivered parcels whose cash hasn't reached the office. */
    public static function outstanding(int $shopId): Builder
    {
        return Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', ConsignmentStatus::Delivered->value)->where('cod_amount', '>', 0)->whereNull('cod_deposit_id');
    }

    public static function heldBy(CourierRider $rider): float
    {
        return round((float) self::outstanding($rider->shop_id)->where('courier_rider_id', $rider->id)->sum('cod_amount'), 2);
    }

    /**
     * @param  list<int>  $parcelIds  the parcels this cash is for
     * @param  array{counted: mixed, date?: ?string, note?: ?string}  $data
     * @param  array{0: ?string, 1: ?int}  $into  cash, or a shop account
     */
    public static function take(CourierRider $rider, array $parcelIds, array $data, array $into, ?int $userId): CodDeposit
    {
        [$ids, $counted, $date] = self::checked($parcelIds, $data, 'Count the cash and enter it.');

        return DB::transaction(function () use ($rider, $ids, $counted, $date, $data, $into, $userId) {
            $parcels = self::claim(self::outstanding($rider->shop_id)->where('courier_rider_id', $rider->id), $ids, $date);
            $expected = round((float) $parcels->sum('cod_amount'), 2);

            if ($counted > $expected) {
                throw ValidationException::withMessages(['counted' => 'That is Rs '.number_format($counted - $expected, 2).' more than these parcels come to. Count again, or check which parcels it is for.']);
            }

            // The rider's own branch, where an advance against them counts too: the two must land in the same drawer.
            $deposit = self::create($rider->shop_id, CourierNetwork::usedBy($rider->shop_id) ? $rider->homeBranchId() : $rider->employee?->branch_id, $rider->id, $date, $expected, $counted, $into, $data['note'] ?? null, $userId);

            self::mark($parcels, $deposit);

            if ((float) $deposit->shortage > 0) {
                Employee::withoutGlobalScopes()->whereKey($rider->employee_id)->lockForUpdate()->firstOrFail()->advances()->create([
                    'shop_id' => $rider->shop_id, 'user_id' => $userId, 'cod_deposit_id' => $deposit->id, 'shop_account_id' => $deposit->shop_account_id, 'type' => AdvanceType::Given,
                    'amount' => $deposit->shortage, 'transaction_date' => $date, 'note' => 'Short on COD deposit '.$deposit->number(),
                ]);
            }

            return $deposit;
        });
    }

    /** Delivered by a partner courier, and not paid to us yet. */
    public static function owedBy(int $shopId, CourierKey $courier): Builder
    {
        return self::outstanding($shopId)->where('forwarded_to', $courier->value);
    }

    /**
     * What a partner courier (ParcelForwards) paid us for parcels it
     * delivered. They keep their charges, so what is missing is an expense,
     * and like a rider's deposit all of the COD comes in first: the shipper
     * is owed it in full whatever the partner kept.
     *
     * In a network it goes to the branch chosen in Courier Setup, head office
     * by default. As cash at any other branch it waits there to be sent on,
     * like the COD that branch's riders hand in.
     *
     * @param  list<int>  $parcelIds
     * @param  array{counted: mixed, date?: ?string, note?: ?string}  $data  counted: what reached us
     * @param  array{0: ?string, 1: ?int}  $into
     */
    public static function fromPartner(int $shopId, CourierKey $courier, array $parcelIds, array $data, array $into, ?int $userId): CodDeposit
    {
        [$ids, $received, $date] = self::checked($parcelIds, $data, 'Enter what they paid you.');

        $network = CourierNetwork::usedBy($shopId);
        $branchId = $network ? CourierNetwork::partnerCodBranchId($shopId) : BranchContext::current()->recordingBranchIdFor($shopId);

        if ($network && ! CourierNetwork::takesPartnerCod($shopId)) {
            throw ValidationException::withMessages(['parcels' => 'Partner couriers pay '.ParcelHubs::branchName($branchId).'. Only they or head office can record it.']);
        }

        return DB::transaction(function () use ($shopId, $branchId, $courier, $ids, $received, $date, $data, $into, $userId) {
            $parcels = self::claim(self::owedBy($shopId, $courier), $ids, $date);
            $expected = round((float) $parcels->sum('cod_amount'), 2);

            if ($received > $expected) {
                throw ValidationException::withMessages(['counted' => 'That is Rs '.number_format($received - $expected, 2).' more than these parcels come to. Check which parcels it is for.']);
            }

            $deposit = self::create($shopId, $branchId, null, $date, $expected, $received, $into, $data['note'] ?? null, $userId, $courier);

            self::mark($parcels, $deposit);

            if ((float) $deposit->partner_charges > 0) {
                Expense::create([
                    'shop_id' => $shopId, 'branch_id' => $deposit->branch_id, 'user_id' => $userId, 'cod_deposit_id' => $deposit->id, 'payment_method' => $deposit->payment_method, 'shop_account_id' => $deposit->shop_account_id,
                    'description' => $courier->label().' charges, COD deposit '.$deposit->number(), 'amount' => $deposit->partner_charges, 'expense_date' => $date,
                ]);
            }

            return $deposit;
        });
    }

    /** @return array{0: list<int>, 1: float, 2: string} parcel ids, amount, date */
    protected static function checked(array $parcelIds, array $data, string $noAmount): array
    {
        $ids = array_values(array_unique(array_map('intval', $parcelIds)));
        $counted = $data['counted'] ?? null;
        $date = (string) ($data['date'] ?? BatchExpiry::today());

        if ($ids === []) {
            throw ValidationException::withMessages(['parcels' => 'Tick the parcels this cash is for.']);
        }

        if (! is_numeric($counted) || (float) $counted < 0) {
            throw ValidationException::withMessages(['counted' => $noAmount]);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today()) {
            throw ValidationException::withMessages(['date' => 'Today or earlier.']);
        }

        return [$ids, round((float) $counted, 2), $date];
    }

    /** @param  Collection<int, Consignment>  $parcels */
    protected static function mark(Collection $parcels, CodDeposit $deposit): void
    {
        foreach (array_chunk($parcels->pluck('id')->all(), 1000) as $ids) {
            Consignment::withoutGlobalScopes()->whereIn('id', $ids)->update(['cod_deposit_id' => $deposit->id]);
        }
    }

    /** These parcels out of the ones still held, locked. @return Collection<int, Consignment> */
    protected static function claim(Builder $held, array $ids, string $date): Collection
    {
        // A few hundred at a time: asked for thousands at once, MySQL reads and locks every parcel in the table.
        $parcels = new Collection(array_merge(...array_map(fn (array $some) => $held->clone()->whereIn('id', $some)->orderBy('id')->lockForUpdate()->get()->all(), array_chunk($ids, 500))));

        if ($parcels->count() !== count($ids)) {
            throw ValidationException::withMessages(['parcels' => 'Some of these parcels were already handed in. Open it again to see what is left.']);
        }

        // Cash can't come in before it was collected.
        if ($date < $parcels->max(fn (Consignment $parcel) => $parcel->deliveredOn())) {
            throw ValidationException::withMessages(['date' => 'One of these parcels was delivered after this date.']);
        }

        return $parcels;
    }

    /**
     * Paid at the counter by whoever collected the parcel: no rider in
     * between. Called inside ParcelDeliveries::collect().
     *
     * @param  array{0: ?string, 1: ?int}  $into
     */
    public static function atOffice(Consignment $parcel, array $into, ?int $userId): void
    {
        $amount = round((float) $parcel->cod_amount, 2);

        if ($amount > 0) {
            $branchId = CourierNetwork::usedBy($parcel->shop_id) ? $parcel->branchHoldingIt() : BranchContext::current()->recordingBranchIdFor($parcel->shop_id);
            $deposit = self::create($parcel->shop_id, $branchId, null, BatchExpiry::today(), $amount, $amount, $into, 'Collected at the office: '.$parcel->tracking_number, $userId);
            $parcel->update(['cod_deposit_id' => $deposit->id]);
        }
    }

    /** Recorded wrongly: the rider holds the cash again. Not once a shipper was paid from it. */
    public static function cancel(CodDeposit $deposit, ?int $userId): void
    {
        DB::transaction(function () use ($deposit, $userId) {
            $deposit = CodDeposit::withoutGlobalScopes()->whereKey($deposit->id)->lockForUpdate()->firstOrFail();

            if ($deposit->isCancelled()) {
                throw ValidationException::withMessages(['deposit' => $deposit->number().' is already cancelled.']);
            }

            if ($deposit->isAtOffice()) {
                throw ValidationException::withMessages(['deposit' => 'This was paid at the office with the parcel. Open the parcel and press Recorded by Mistake instead.']);
            }

            self::release($deposit, $userId);
        });
    }

    /** Undoes a deposit and its shortage. Inside a transaction. */
    public static function release(CodDeposit $deposit, ?int $userId): void
    {
        if ($deposit->cod_remittance_id !== null) {
            throw ValidationException::withMessages(['deposit' => 'This cash went to head office on '.$deposit->remittance?->number().'. Cancel that first.']);
        }

        $parcels = Consignment::withoutGlobalScopes()->where('cod_deposit_id', $deposit->id)->lockForUpdate()->get();

        if (($paid = $parcels->first(fn (Consignment $parcel) => $parcel->shipper_payout_id !== null)) !== null) {
            throw ValidationException::withMessages(['deposit' => 'The shipper was already paid for '.$paid->tracking_number.'. Cancel that payout first.']);
        }

        $shortage = EmployeeAdvance::withoutGlobalScopes()->where('cod_deposit_id', $deposit->id)->where('status', '!=', RecordStatus::Cancelled->value)->first();

        if ($shortage !== null) {
            try {
                Payroll::cancelAdvance($shortage, $userId, 'Deposit '.$deposit->number().' cancelled', fromDeposit: true);
            } catch (ValidationException) {
                throw ValidationException::withMessages(['deposit' => 'Part of the shortage on it was already repaid or written off, so it can\'t be cancelled.']);
            }
        }

        $charges = Expense::withoutGlobalScopes()->where('cod_deposit_id', $deposit->id)->where('status', '!=', RecordStatus::Cancelled->value)->first();

        if ($charges !== null) {
            CancelExpense::handle($charges, $userId, 'Deposit '.$deposit->number().' cancelled', fromOwner: true);
        }

        foreach ($parcels as $parcel) {
            $parcel->update(['cod_deposit_id' => null]);
        }

        $deposit->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId]);
    }

    /**
     * In a network, cash taken at a branch waits there until it is sent to
     * head office (CodRemittances); put straight into one of head office's
     * accounts, it is already there.
     *
     * @return array{at_head_office?: bool}
     */
    protected static function placeInNetwork(int $shopId, ?int $branchId, ?int $accountId): array
    {
        if (! CourierNetwork::usedBy($shopId)) {
            return [];
        }

        $main = CourierNetwork::headOfficeId($shopId);

        if ($accountId === null) {
            // A franchise never holds a shipper's cash (owner, 2026-12-21).
            if (($franchise = Franchises::runningAt($shopId, $branchId)) !== null) {
                throw ValidationException::withMessages(['paidFrom' => $franchise->branch->name.' is a franchise: its COD goes straight into one of head office\'s accounts.']);
            }

            return ['at_head_office' => ($branchId ?? $main) === $main];
        }

        CourierNetwork::assertOfficeAccount($shopId, $accountId);

        return ['at_head_office' => true];
    }

    /** @param  array{0: ?string, 1: ?int}  $into */
    protected static function create(int $shopId, ?int $branchId, ?int $riderId, string $date, float $expected, float $counted, array $into, ?string $note, ?int $userId, ?CourierKey $courier = null): CodDeposit
    {
        $paidInto = SalePaymentMethod::paymentAttributes($into[0], $into[1], $shopId, $expected);

        if ($paidInto['payment_method'] === null) {
            throw ValidationException::withMessages(['paidFrom' => 'Choose where the cash goes: cash in hand or one of your accounts.']);
        }

        return CodDeposit::create($paidInto + self::placeInNetwork($shopId, $branchId, $paidInto['shop_account_id']) + [
            'shop_id' => $shopId, 'branch_id' => $branchId, 'courier_rider_id' => $riderId, 'deposit_date' => $date, 'expected' => $expected, 'counted' => $counted,
            'courier' => $courier, 'shortage' => $courier === null ? round($expected - $counted, 2) : 0, 'partner_charges' => $courier === null ? 0 : round($expected - $counted, 2), 'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $userId,
        ]);
    }
}
