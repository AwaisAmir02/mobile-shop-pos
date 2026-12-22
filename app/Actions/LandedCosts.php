<?php

namespace App\Actions;

use App\Enums\LandedChargeKind;
use App\Enums\RecordStatus;
use App\Models\LandedCharge;
use App\Models\LandedChargeAllocation;
use App\Models\ImportShipment;
use App\Models\ShopAccount;
use App\Models\StockIn;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Landed cost (Company group P2): customs duty, the clearing agent, port and
 * inland freight and the like, paid to land a shipment, spread over the
 * batches its receipts made, by their value or quantity, so what the stock
 * really cost is what it sells at.
 *
 * A charge is recorded when it is paid (cash or a shop account; it joins Cash
 * & Balances). Each batch's share raises its unit cost: the units still in
 * stock carry it from now on, and the share of units already sold goes to
 * Inventory Adjustments, as a vendor invoice's correction does, because those
 * sales keep the cost they were made at. The vendor's bill and what they are
 * owed (total_cost) never change.
 *
 * A charge can be cancelled while its batches stand exactly as it left them
 * (nothing sold, returned or charged on top since); the later ones first.
 */
class LandedCosts
{
    public static function record(ImportShipment $shipment, mixed $kind, ?string $label, mixed $amount, string $paidOn, string $paidFrom, ?int $userId): LandedCharge
    {
        $kind = LandedChargeKind::tryFrom((string) $kind) ?? throw ValidationException::withMessages(['chargeKind' => 'Choose what the charge was for.']);

        if (! is_numeric($amount) || round((float) $amount, 2) <= 0 || (float) $amount > 9999999999) {
            throw ValidationException::withMessages(['chargeAmount' => 'Enter what was paid.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn) || $paidOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['chargePaidOn' => 'Enter the day it was paid, today or earlier.']);
        }

        [$method, $accountId] = self::paidFrom($shipment->shop_id, $paidFrom);
        $amount = round((float) $amount, 2);

        return DB::transaction(function () use ($shipment, $kind, $label, $amount, $paidOn, $method, $accountId, $userId) {
            $shipment = ImportShipment::withoutGlobalScopes()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

            if ($shipment->cancelled_at !== null) {
                throw ValidationException::withMessages(['chargeAmount' => 'This shipment is cancelled.']);
            }

            if (Inspections::awaitingOnShipment($shipment)) {
                throw ValidationException::withMessages(['chargeAmount' => 'Some of this shipment is still awaiting inspection. Inspect it first, so the charge is spread over what passed.']);
            }

            $batches = StockIn::withoutGlobalScopes()->whereIn('id', ImportShipments::batches($shipment)->pluck('id'))->orderBy('id')->lockForUpdate()->get();

            if ($batches->isEmpty()) {
                throw ValidationException::withMessages(['chargeAmount' => 'Receive the goods on this shipment first: a charge is spread over what arrived.']);
            }

            // Round B: a batch split by a transfer keeps the cost its other half took to another branch.
            foreach ($batches as $batch) {
                if ($split = $batch->splitReason()) {
                    throw ValidationException::withMessages(['chargeAmount' => "Some of {$batch->product_name} {$split} at its cost before this charge, so the charge can't be spread into it now."]);
                }
            }

            $weights = $batches->map(fn (StockIn $batch) => $shipment->allocation_basis === 'quantity'
                ? (float) $batch->quantity
                : Quantity::money($batch->cost_price ?? 0, $batch->quantity))->all();

            if (array_sum($weights) <= 0) {
                throw ValidationException::withMessages(['chargeAmount' => 'The goods on this shipment have no '.($shipment->allocation_basis === 'quantity' ? 'quantity' : 'cost').' to spread a charge by.']);
            }

            $charge = LandedCharge::create([
                'shop_id' => $shipment->shop_id,
                'branch_id' => $batches->first()->branch_id,
                'import_shipment_id' => $shipment->id,
                'kind' => $kind,
                'label' => filled($label) ? mb_substr(trim((string) $label), 0, 100) : null,
                'amount' => $amount,
                'paid_on' => $paidOn,
                'payment_method' => $method,
                'shop_account_id' => $accountId,
                'user_id' => $userId,
            ]);

            foreach (self::spread((int) round($amount * 100), $weights) as $i => $paise) {
                $batch = $batches[$i];
                $share = $paise / 100;
                $before = (float) $batch->cost_price;
                $after = round($before + $share / (float) $batch->quantity, 2);
                $onHand = round(Quantity::money($after, $batch->quantity_remaining) - Quantity::money($before, $batch->quantity_remaining), 2);

                $batch->update(['cost_price' => $after, 'landed_cost' => round((float) $batch->landed_cost + $share, 2)]);

                LandedChargeAllocation::create([
                    'shop_id' => $shipment->shop_id,
                    'landed_charge_id' => $charge->id,
                    'stock_in_id' => $batch->id,
                    'amount' => $share,
                    'inventory_amount' => $onHand,
                    'sold_amount' => round($share - $onHand, 2),
                    'remaining_at' => Quantity::normalize($batch->quantity_remaining),
                    'cost_before' => $before,
                    'cost_after' => $after,
                ]);
            }

            return $charge->fresh('allocations');
        });
    }

    public static function cancel(LandedCharge $charge, ?string $reason, ?int $userId): void
    {
        DB::transaction(function () use ($charge, $reason, $userId) {
            $charge = LandedCharge::withoutGlobalScopes()->whereKey($charge->id)->lockForUpdate()->firstOrFail();

            if ($charge->isCancelled()) {
                return;
            }

            foreach ($charge->allocations as $allocation) {
                $batch = StockIn::withoutGlobalScopes()->whereKey($allocation->stock_in_id)->lockForUpdate()->firstOrFail();

                if (Quantity::compare($batch->quantity_remaining, $allocation->remaining_at) !== 0 || round((float) $batch->cost_price, 2) !== round((float) $allocation->cost_after, 2)) {
                    throw ValidationException::withMessages(['charge' => $batch->product_name.' has been sold, returned or charged again since, so this charge can\'t be taken back out. Cancel the later charges first, or leave it.']);
                }
            }

            foreach ($charge->allocations as $allocation) {
                StockIn::withoutGlobalScopes()->whereKey($allocation->stock_in_id)->update([
                    'cost_price' => $allocation->cost_before,
                    'landed_cost' => DB::raw('landed_cost - '.round((float) $allocation->amount, 2)),
                ]);
            }

            $charge->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => filled($reason) ? mb_substr(trim((string) $reason), 0, 255) : null]);
        });
    }

    /**
     * What landing the shipment cost on top of the vendor's prices, per batch.
     *
     * @return array{charges: float, goods: float, byBatch: list<array{batch: StockIn, landed: float, unitBefore: float, unitNow: float}>}
     */
    public static function summary(ImportShipment $shipment): array
    {
        $batches = ImportShipments::batches($shipment);

        return [
            'charges' => round((float) $shipment->charges()->where('status', 'active')->sum('amount'), 2),
            'goods' => round((float) $batches->sum('total_cost'), 2),
            'byBatch' => $batches->map(fn (StockIn $batch) => [
                'batch' => $batch,
                'landed' => round((float) $batch->landed_cost, 2),
                'unitBefore' => round((float) $batch->cost_price - (float) $batch->landed_cost / max((float) $batch->quantity, 0.001), 2),
                'unitNow' => round((float) $batch->cost_price, 2),
            ])->all(),
        ];
    }

    /**
     * Whole paise over the weights, the remainders to the largest fractions, so the shares add up exactly.
     *
     * @param  list<float>  $weights
     * @return list<int>
     */
    protected static function spread(int $paise, array $weights): array
    {
        $total = array_sum($weights);
        $exact = array_map(fn ($w) => $paise * $w / $total, $weights);
        $shares = array_map(fn ($x) => (int) floor($x), $exact);
        $left = $paise - array_sum($shares);
        $order = array_keys($exact);
        usort($order, fn ($a, $b) => ($exact[$b] - $shares[$b]) <=> ($exact[$a] - $shares[$a]));

        foreach (array_slice($order, 0, $left) as $i) {
            $shares[$i]++;
        }

        return $shares;
    }

    /** "cash" or a shop account's id: [payment_method, shop_account_id]. */
    public static function paidFrom(int $shopId, string $paidFrom): array
    {
        if ($paidFrom === 'cash') {
            return ['cash', null];
        }

        $account = ctype_digit($paidFrom) ? ShopAccount::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $paidFrom) : null;

        return $account !== null ? ['account', $account->id] : throw ValidationException::withMessages(['chargePaidFrom' => 'Choose where it was paid from.']);
    }
}
