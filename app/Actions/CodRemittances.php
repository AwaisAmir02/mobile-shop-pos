<?php

namespace App\Actions;

use App\Enums\RecordStatus;
use App\Enums\RemittanceStatus;
use App\Enums\SalePaymentMethod;
use App\Models\CodDeposit;
use App\Models\CodRemittance;
use App\Models\Consignment;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A branch's cash going to head office (Courier Network N1). All COD ends up
 * there, and shippers are paid from there: a parcel is ready to pay once its
 * deposit has arrived (CodDeposit::at_head_office), not while it sits in a
 * branch's drawer or is on its way.
 *
 * The money leaves the branch's cash the day it is sent and is in nobody's
 * drawer until head office counts it. If they count less, the missing part
 * is back on the branch's cash to explain; the shippers are still owed in
 * full.
 */
class CodRemittances
{
    /** Cash deposits still at a branch. */
    public static function waiting(int $shopId, ?int $branchId = null): Builder
    {
        return CodDeposit::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', '!=', RecordStatus::Cancelled->value)->where('at_head_office', false)->whereNull('cod_remittance_id')
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId));
    }

    /**
     * @param  list<int>  $depositIds
     * @param  array{other?: mixed, date?: ?string, note?: ?string}  $data  other: cash that isn't COD, such as walk-in payments
     */
    public static function send(int $shopId, int $branchId, array $depositIds, array $data, ?int $userId): CodRemittance
    {
        $ids = array_values(array_unique(array_map('intval', $depositIds)));
        $other = filled($data['other'] ?? null) ? $data['other'] : 0;
        $date = self::date($data['date'] ?? null);

        if ($branchId === CourierNetwork::headOfficeId($shopId)) {
            throw ValidationException::withMessages(['branch' => 'This is head office: its cash is already here.']);
        }

        if (! is_numeric($other) || (float) $other < 0) {
            throw ValidationException::withMessages(['other' => 'Enter the other cash sent with it, or 0.']);
        }

        return DB::transaction(function () use ($shopId, $branchId, $ids, $other, $date, $data, $userId) {
            $deposits = self::waiting($shopId, $branchId)->whereIn('id', $ids)->lockForUpdate()->get();

            if ($deposits->count() !== count($ids)) {
                throw ValidationException::withMessages(['deposits' => 'Some of this cash was already sent. Open it again to see what is left.']);
            }

            if ($deposits->isNotEmpty() && $date < $deposits->max(fn (CodDeposit $deposit) => $deposit->deposit_date->toDateString())) {
                throw ValidationException::withMessages(['date' => 'Some of this cash came in after this date.']);
            }

            $cod = round((float) $deposits->sum('counted'), 2);

            if (round($cod + (float) $other, 2) <= 0) {
                throw ValidationException::withMessages(['deposits' => 'Tick the cash you are sending.']);
            }

            $remittance = CodRemittance::create(['shop_id' => $shopId, 'branch_id' => $branchId, 'sent_on' => $date, 'cod_amount' => $cod, 'other_amount' => round((float) $other, 2), 'note' => filled($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 255) : null, 'user_id' => $userId]);
            CodDeposit::withoutGlobalScopes()->whereIn('id', $ids)->update(['cod_remittance_id' => $remittance->id]);

            return $remittance;
        });
    }

    /**
     * Head office counted it.
     *
     * @param  array{counted: mixed, date?: ?string}  $data
     * @param  array{0: ?string, 1: ?int}  $into  head office's cash, or an account
     */
    public static function receive(CodRemittance $remittance, array $data, array $into, ?int $userId): CodRemittance
    {
        CourierNetwork::assertHeadOffice($remittance->shop_id, 'counted');
        $counted = $data['counted'] ?? null;
        $date = self::date($data['date'] ?? null);

        if (! is_numeric($counted) || (float) $counted <= 0) {
            throw ValidationException::withMessages(['counted' => 'Count the cash and enter it.']);
        }

        return DB::transaction(function () use ($remittance, $counted, $date, $into, $userId) {
            $remittance = self::locked($remittance);
            $counted = round((float) $counted, 2);

            if ($counted > $remittance->sentAmount()) {
                throw ValidationException::withMessages(['counted' => 'That is Rs '.number_format($counted - $remittance->sentAmount(), 2).' more than was sent. Count again.']);
            }

            if ($date < $remittance->sent_on->toDateString()) {
                throw ValidationException::withMessages(['date' => 'It was sent after this date.']);
            }

            $paidInto = SalePaymentMethod::paymentAttributes($into[0], $into[1], $remittance->shop_id, $counted);

            if ($paidInto['payment_method'] === null) {
                throw ValidationException::withMessages(['paidFrom' => 'Choose where the cash goes: cash in hand or one of your accounts.']);
            }

            CourierNetwork::assertOfficeAccount($remittance->shop_id, $paidInto['shop_account_id']);
            $remittance->update($paidInto + ['status' => RemittanceStatus::Received, 'received_amount' => $counted, 'received_on' => $date, 'received_by' => $userId]);
            CodDeposit::withoutGlobalScopes()->where('cod_remittance_id', $remittance->id)->update(['at_head_office' => true]);

            return $remittance;
        });
    }

    /** Sent or received by mistake: the cash is at the branch again. Not once a shipper was paid from it. */
    public static function cancel(CodRemittance $remittance, ?int $userId): void
    {
        DB::transaction(function () use ($remittance, $userId) {
            $remittance = CodRemittance::withoutGlobalScopes()->whereKey($remittance->id)->lockForUpdate()->firstOrFail();

            if ($remittance->status === RemittanceStatus::Cancelled) {
                throw ValidationException::withMessages(['remittance' => $remittance->number().' is already cancelled.']);
            }

            if ($remittance->status === RemittanceStatus::Received) {
                CourierNetwork::assertHeadOffice($remittance->shop_id, 'remittance');
                $deposits = CodDeposit::withoutGlobalScopes()->where('cod_remittance_id', $remittance->id)->pluck('id');
                $paid = Consignment::withoutGlobalScopes()->whereIn('cod_deposit_id', $deposits)->whereNotNull('shipper_payout_id')->lockForUpdate()->first();

                if ($paid !== null) {
                    throw ValidationException::withMessages(['remittance' => 'The shipper was already paid for '.$paid->tracking_number.'. Cancel that payout first.']);
                }
            }

            CodDeposit::withoutGlobalScopes()->where('cod_remittance_id', $remittance->id)->update(['cod_remittance_id' => null, 'at_head_office' => false]);
            $remittance->update(['status' => RemittanceStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId]);
        });
    }

    protected static function date(?string $date): string
    {
        $date = (string) ($date ?: BatchExpiry::today());

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today()) {
            throw ValidationException::withMessages(['date' => 'Today or earlier.']);
        }

        return $date;
    }

    protected static function locked(CodRemittance $remittance): CodRemittance
    {
        $remittance = CodRemittance::withoutGlobalScopes()->whereKey($remittance->id)->lockForUpdate()->firstOrFail();

        if ($remittance->status !== RemittanceStatus::Sent) {
            throw ValidationException::withMessages(['counted' => $remittance->number().' is already '.mb_strtolower($remittance->status->label()).'.']);
        }

        return $remittance;
    }
}
