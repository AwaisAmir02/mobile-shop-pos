<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\RecordStatus;
use App\Enums\SaleLineKind;
use App\Enums\SalePaymentMethod;
use App\Enums\SaleSource;
use App\Enums\ShipperBilling;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\CourierSetting;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\ShipperAccount;
use App\Models\ShipperPayout;
use App\Models\ShipperPayoutItem;
use App\Models\Shop;
use App\Models\WithholdingPayment;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use App\Support\SalesTax;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paying shippers their COD (Courier group C3). A parcel can be paid out once
 * its cash has reached the office (CodDeposits), never on a rider's word.
 *
 *   COD collected
 *   − tax withheld: the courier's own rate on the gross COD of each parcel
 *     (CourierSetting, off until it sets one)
 *   − the courier's charges, for a shipper who pays them out of their COD
 *   = what the shipper gets
 *
 * The charges are a bill like any other (SaleSource::Courier), paid by "taken
 * off COD" (SalePaymentMethod::Cod), which moves no money. A parcel's charge
 * is on one bill only: its sale_id, whether that is a payout's or a monthly
 * invoice's. Returned parcels carry a charge and no cash.
 */
class ShipperPayouts
{
    /**
     * Parcels a payout can hold, oldest first: cash at the office not paid
     * out yet, and for a shipper charged out of COD, charges on no bill yet.
     *
     * @return Collection<int, Consignment>
     */
    public static function waiting(Customer $customer): Collection
    {
        $takesCharges = self::takesCharges($customer);

        return Consignment::withoutGlobalScopes()->where('shop_id', $customer->shop_id)->where('customer_id', $customer->id)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', ConsignmentStatus::Delivered->value)->where('cod_amount', '>', 0)->whereIn('cod_deposit_id', self::arrived($customer->shop_id))->whereNull('shipper_payout_id'))
                // A COD parcel's charge waits for its cash, so the two come off together.
                ->when($takesCharges, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull('sale_id')->where('charged_amount', '>', 0)
                    ->where(fn ($q) => $q->where('status', ConsignmentStatus::Returned->value)->orWhere('cod_amount', '<=', 0)->orWhereNotNull('shipper_payout_id')))))
            ->orderByRaw('COALESCE(delivered_at, returned_at)')->orderBy('id')->get();
    }

    /** Deposits whose cash shippers can be paid from: at the office, and in a network at head office. */
    public static function arrived(int $shopId): Builder
    {
        return CodDeposit::withoutGlobalScopes()->where('shop_id', $shopId)->where('at_head_office', true)->select('id');
    }

    public static function takesCharges(Customer $customer): bool
    {
        return ShipperAccount::of($customer)->billing === ShipperBilling::Cod;
    }

    /**
     * What a payout of these parcels comes to.
     *
     * @param  Collection<int, Consignment>  $parcels
     * @return array{lines: array<int, array{cod: float, tax: float, charge: float, returned: bool}>, cod: float, tax_rate: ?float, tax: float, charges: float, sales_tax: float, net: float}
     */
    public static function quote(Customer $customer, Collection $parcels): array
    {
        $takesCharges = self::takesCharges($customer);
        $rate = CourierSetting::of($customer->shop_id)->codTaxRate();
        $lines = [];

        foreach ($parcels as $parcel) {
            $cod = $parcel->status === ConsignmentStatus::Delivered && $parcel->shipper_payout_id === null ? round((float) $parcel->cod_amount, 2) : 0.0;
            $lines[$parcel->id] = [
                'cod' => $cod,
                'tax' => $rate === null ? 0.0 : round($cod * $rate / 100, 2),
                'charge' => $takesCharges && $parcel->sale_id === null ? round((float) $parcel->charged_amount, 2) : 0.0,
                'returned' => $parcel->status === ConsignmentStatus::Returned,
            ];
        }

        $sum = fn (string $key) => round(array_sum(array_column($lines, $key)), 2);
        [$cod, $tax, $charges] = [$sum('cod'), $sum('tax'), $sum('charge')];
        $salesTax = SalesTax::compute(Shop::findOrFail($customer->shop_id), $charges, null, null)['added'];

        return ['lines' => $lines, 'cod' => $cod, 'tax_rate' => $rate, 'tax' => $tax, 'charges' => $charges, 'sales_tax' => $salesTax, 'net' => round($cod - $tax - $charges - $salesTax, 2)];
    }

    /**
     * @param  list<int>  $parcelIds
     * @param  array{date?: ?string, reference?: ?string, note?: ?string}  $data
     * @param  array{0: ?string, 1: ?int}  $from  cash, or a shop account
     */
    public static function pay(Customer $customer, array $parcelIds, array $data, array $from, ?int $userId): ShipperPayout
    {
        CourierNetwork::assertHeadOffice($customer->shop_id, 'parcels');
        $ids = array_values(array_unique(array_map('intval', $parcelIds)));
        $date = (string) ($data['date'] ?? BatchExpiry::today());

        if ($ids === []) {
            throw ValidationException::withMessages(['parcels' => 'Tick the parcels to pay for.']);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date > BatchExpiry::today()) {
            throw ValidationException::withMessages(['date' => 'Today or earlier.']);
        }

        return DB::transaction(function () use ($customer, $ids, $data, $date, $from, $userId) {
            // One payout at a time per shipper: two at once can't both find the same parcel waiting.
            Customer::withoutGlobalScopes()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            // A few hundred at a time: asked for thousands at once, MySQL reads and locks every parcel in the table.
            foreach (array_chunk($ids, 500) as $some) {
                Consignment::withoutGlobalScopes()->whereIn('id', $some)->orderBy('id')->lockForUpdate()->pluck('id');
            }

            $parcels = self::waiting($customer)->whereIn('id', $ids);

            if ($parcels->count() !== count($ids)) {
                throw ValidationException::withMessages(['parcels' => 'Some of these parcels were already paid for. Open it again to see what is left.']);
            }

            $quote = self::quote($customer, $parcels);

            if ($quote['net'] < 0) {
                throw ValidationException::withMessages(['parcels' => 'Your charges are Rs '.number_format(-$quote['net'], 2).' more than their COD. Leave some returned parcels for the next payout, or send them an invoice for the charges.']);
            }

            $paidFrom = SalePaymentMethod::paymentAttributes($from[0], $from[1], $customer->shop_id, $quote['net']);

            if ($quote['net'] > 0 && $paidFrom['payment_method'] === null) {
                throw ValidationException::withMessages(['paidFrom' => 'Choose where the money comes from: cash or one of your accounts.']);
            }

            $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
            $payout = ShipperPayout::create($paidFrom + [
                'shop_id' => $customer->shop_id, 'branch_id' => CourierNetwork::usedBy($customer->shop_id) ? CourierNetwork::headOfficeId($customer->shop_id) : BranchContext::current()->recordingBranchIdFor($customer->shop_id), 'customer_id' => $customer->id, 'payout_date' => $date,
                'cod_total' => $quote['cod'], 'tax_rate' => $quote['tax'] > 0 ? $quote['tax_rate'] : null, 'tax_withheld' => $quote['tax'], 'charges' => $quote['charges'], 'sales_tax' => $quote['sales_tax'],
                'net_amount' => $quote['net'], 'reference' => $text('reference', 60), 'note' => $text('note', 255), 'user_id' => $userId,
            ]);

            $sale = $quote['charges'] > 0 ? self::bill($payout, $quote, $userId) : null;

            // Together, not one by one: a big shipper's week is thousands of parcels.
            foreach (array_chunk($quote['lines'], 500, true) as $lines) {
                ShipperPayoutItem::withoutGlobalScopes()->insert(array_map(fn (int $id, array $line) => ['shop_id' => $payout->shop_id, 'shipper_payout_id' => $payout->id, 'consignment_id' => $id, 'cod_amount' => $line['cod'], 'tax_withheld' => $line['tax'], 'charge' => $line['charge'], 'created_at' => now(), 'updated_at' => now()], array_keys($lines), $lines));
                Consignment::withoutGlobalScopes()->whereIn('id', array_keys(array_filter($lines, fn (array $line) => $line['cod'] > 0)))->update(['shipper_payout_id' => $payout->id]);

                if ($sale !== null) {
                    Consignment::withoutGlobalScopes()->whereIn('id', array_keys(array_filter($lines, fn (array $line) => $line['charge'] > 0)))->update(['sale_id' => $sale->id]);
                }
            }

            return $payout->fresh();
        });
    }

    /** Recorded wrongly, or the transfer failed: its parcels wait for a payout again, and the bill for the charges is cancelled. */
    public static function cancel(ShipperPayout $payout, ?int $userId): void
    {
        CourierNetwork::assertHeadOffice($payout->shop_id, 'payout');

        DB::transaction(function () use ($payout, $userId) {
            Shop::whereKey($payout->shop_id)->lockForUpdate()->first();
            $payout = ShipperPayout::withoutGlobalScopes()->whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if ($payout->isCancelled()) {
                throw ValidationException::withMessages(['payout' => $payout->number().' is already cancelled.']);
            }

            if ((float) $payout->tax_withheld > self::taxHeld($payout->shop_id)) {
                throw ValidationException::withMessages(['payout' => 'The tax withheld on this payout was already paid over. Cancel that payment first.']);
            }

            $payout->update(['status' => RecordStatus::Cancelled, 'cancelled_at' => now(), 'cancelled_by' => $userId]);

            Consignment::withoutGlobalScopes()->where('shop_id', $payout->shop_id)->where('shipper_payout_id', $payout->id)->update(['shipper_payout_id' => null]);

            if ($payout->sale_id !== null) {
                Consignment::withoutGlobalScopes()->where('shop_id', $payout->shop_id)->where('sale_id', $payout->sale_id)->update(['sale_id' => null]);
            }

            if ($payout->sale !== null && ! $payout->sale->isCancelled()) {
                CancelSale::handle($payout->sale, $userId, 'Shipper payout '.$payout->number().' cancelled');
            }
        });
    }

    /** Withheld from shippers and not paid over yet. */
    public static function taxHeld(int $shopId): float
    {
        $withheld = (float) ShipperPayout::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', '!=', RecordStatus::Cancelled->value)->sum('tax_withheld');
        $paid = (float) WithholdingPayment::withoutGlobalScopes()->where('shop_id', $shopId)->where('kind', WithholdingPayment::KIND_COD)->where('status', '!=', RecordStatus::Cancelled->value)->sum('amount');

        return round($withheld - $paid, 2);
    }

    /** The courier's charges as a bill, paid out of the COD it holds. */
    protected static function bill(ShipperPayout $payout, array $quote, ?int $userId): Sale
    {
        $date = $payout->payout_date->toDateString();
        $sale = CreateSale::handle(
            lines: [], invoiceDiscount: 0.0, customerId: $payout->customer_id, userId: $userId, saleDate: $date, amountPaid: 0.0, shopId: $payout->shop_id,
            attributes: ['source' => SaleSource::Courier, 'branch_id' => $payout->branch_id], services: self::chargeLines($quote['lines']), salesTax: true,
        );

        $sale->payments()->create([
            'shop_id' => $sale->shop_id, 'user_id' => $userId, 'amount' => $sale->total, 'payment_date' => $date, 'payment_method' => SalePaymentMethod::Cod->value, 'shop_account_id' => null, 'note' => 'Payout '.$payout->number(),
        ]);
        $payout->update(['sale_id' => $sale->id]);

        return $sale;
    }

    /**
     * A bill's lines for parcels' charges; the statement lists each parcel.
     *
     * @param  array<int, array{charge: float, returned: bool}>  $lines
     * @return list<array{kind: string, name: string, unit_price: float, quantity: int}>
     */
    public static function chargeLines(array $lines): array
    {
        return collect($lines)->filter(fn (array $line) => $line['charge'] > 0)
            ->groupBy(fn (array $line) => $line['returned'] ? 'returned' : 'delivered')->sortKeys()
            ->map(fn (Collection $group, string $kind) => [
                'kind' => SaleLineKind::Custom->value,
                'name' => ($kind === 'returned' ? 'Return charges' : 'Delivery charges').', '.$group->count().' '.($group->count() === 1 ? 'parcel' : 'parcels'),
                'unit_price' => round($group->sum('charge'), 2), 'quantity' => 1,
            ])->values()->all();
    }
}
