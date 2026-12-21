<?php

namespace App\Actions;

use App\Enums\ConsignmentStatus;
use App\Enums\SaleSource;
use App\Enums\ShipperBilling;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\ShipperAccount;
use App\Models\ShipperPayout;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bills for shippers who pay by the month (Courier group C4). An invoice is a
 * plain sale on credit with the parcels' charges on it, so it is owed, paid
 * and reminded about like any other bill; the statement lists each parcel.
 *
 * A shipper charged out of their COD can be invoiced too, for what no payout
 * will take: returned parcels and ones with no cash to collect. Their COD
 * parcels' charges wait for the payout (ShipperPayouts).
 */
class ShipperInvoices
{
    /** Charges on no bill yet, for parcels finished on or before $upTo. */
    public static function unbilled(int $shopId, string $upTo): Builder
    {
        return Consignment::withoutGlobalScopes()->where('consignments.shop_id', $shopId)->whereNotNull('customer_id')->whereNull('sale_id')->where('charged_amount', '>', 0)
            ->where('charged_on', '<=', $upTo)
            ->where(fn ($q) => $q->whereIn('customer_id', self::monthlyIds($shopId))
                ->orWhere('status', ConsignmentStatus::Returned->value)->orWhere('cod_amount', '<=', 0)->orWhereNotNull('shipper_payout_id'));
    }

    /** @return Collection<int, int> */
    public static function monthlyIds(int $shopId): Collection
    {
        return ShipperAccount::withoutGlobalScopes()->where('shop_id', $shopId)->where('billing', ShipperBilling::Monthly->value)->pluck('customer_id');
    }

    public static function create(Customer $customer, string $upTo, ?int $userId): Sale
    {
        CourierNetwork::assertHeadOffice($customer->shop_id, 'upTo');
        $today = BatchExpiry::today();

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $upTo) || $upTo > $today) {
            throw ValidationException::withMessages(['upTo' => 'Today or earlier.']);
        }

        return DB::transaction(function () use ($customer, $upTo, $today, $userId) {
            // The payout's lock too: a charge can't go on both.
            Customer::withoutGlobalScopes()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $parcels = self::unbilled($customer->shop_id, $upTo)->where('customer_id', $customer->id)->orderBy('charged_on')->orderBy('id')->lockForUpdate()->get();

            if ($parcels->isEmpty()) {
                throw ValidationException::withMessages(['upTo' => 'There is nothing to bill '.($customer->business_name ?: $customer->name).' for up to this date.']);
            }

            $sale = CreateSale::handle(
                lines: [], invoiceDiscount: 0.0, customerId: $customer->id, userId: $userId, saleDate: $today, amountPaid: 0.0, shopId: $customer->shop_id,
                attributes: ['source' => SaleSource::Courier, 'branch_id' => BranchContext::current()->recordingBranchIdFor($customer->shop_id)],
                services: ShipperPayouts::chargeLines($parcels->map(fn (Consignment $parcel) => ['charge' => (float) $parcel->charged_amount, 'returned' => $parcel->status === ConsignmentStatus::Returned])->all()),
                salesTax: true,
            );

            foreach (array_chunk($parcels->modelKeys(), 1000) as $ids) {
                Consignment::withoutGlobalScopes()->whereIn('id', $ids)->update(['sale_id' => $sale->id]);
            }

            return $sale;
        });
    }

    /** One invoice for every monthly shipper with something to bill. @return int how many were made */
    public static function createAll(int $shopId, string $upTo, ?int $userId): int
    {
        $ids = self::unbilled($shopId, $upTo)->whereIn('customer_id', self::monthlyIds($shopId))->distinct()->pluck('customer_id');

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['upTo' => 'No monthly shipper has anything to bill up to this date.']);
        }

        foreach (Customer::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $ids)->orderBy('id')->get() as $customer) {
            self::create($customer, $upTo, $userId);
        }

        return $ids->count();
    }

    /** Invoices this made: a courier's bills to shippers that no payout already took. */
    public static function made(int $shopId): Builder
    {
        return Sale::query()->where('sales.shop_id', $shopId)->where('source', SaleSource::Courier->value)->whereNotNull('customer_id')
            ->whereNotIn('sales.id', ShipperPayout::withoutGlobalScopes()->where('shop_id', $shopId)->whereNotNull('sale_id')->select('sale_id'));
    }
}
