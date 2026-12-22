<?php

namespace App\Actions;

use App\Enums\LoyaltyEntryType;
use App\Enums\RecordStatus;
use App\Enums\RetailTool;
use App\Enums\SalePaymentMethod;
use App\Models\LoyaltyDraw;
use App\Models\LoyaltyEntry;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Support\BatchExpiry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A customer's loyalty points, kept the way store credit is (StoreCredit):
 * each earn is a lot that keeps what is left of it, and anything going out
 * (used on a sale, expired, taken back) draws from the lots that expire
 * soonest, never-expiring last, and records which (LoyaltyDraw).
 *
 * A sale earns points on what it was paid for in money (its total, less
 * anything paid in points, store credit, a trade-in, an exchange or other
 * payments that move no money, less what was returned), one point per so
 * many rupees, at the rate it first earned at. syncForSale() keeps what a
 * sale has given in step whenever that changes: made, edited, returned,
 * return cancelled, cancelled. Points already used aren't recovered: a
 * take-back takes only what is left.
 *
 * Using points is a Loyalty points payment on the sale, at the shop's value
 * per point: no money moves (MoneyFlow skips it).
 */
class LoyaltyPoints
{
    /** Payments that move no money, so a sale earns nothing on them. */
    public const NOT_MONEY = [
        SalePaymentMethod::LoyaltyPoints,
        SalePaymentMethod::StoreCredit,
        SalePaymentMethod::TradeIn,
        SalePaymentMethod::Exchange,
        SalePaymentMethod::GiftVoucher,
        SalePaymentMethod::Deposit,
        SalePaymentMethod::Contra,
        SalePaymentMethod::TaxWithheld,
        SalePaymentMethod::Cod,
    ];

    /** Whether the shop gives points now: its trade and plan have the tool, and the owner set it up and switched it on. */
    public static function activeFor(?Shop $shop): bool
    {
        return $shop !== null
            && $shop->loyalty_enabled
            && (float) $shop->loyalty_rupees_per_point > 0
            && (float) $shop->loyalty_point_value > 0
            && $shop->usesTool(RetailTool::Loyalty);
    }

    /** What the customer holds: every active entry added up. */
    public static function balance(int $customerId): int
    {
        return (int) LoyaltyEntry::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->where('status', RecordStatus::Active->value)
            ->sum('points');
    }

    /** What can be used today: points not yet past their expiry date. */
    public static function spendable(int $customerId, ?string $today = null): int
    {
        return (int) self::lots($customerId, $today ?? BatchExpiry::today())->sum('remaining');
    }

    /** Rupees $points are worth at the shop's value per point. */
    public static function valueOf(Shop $shop, int $points): float
    {
        return round($points * (float) $shop->loyalty_point_value, 2);
    }

    /**
     * Points paying for part of a sale: a Loyalty points payment of their
     * value, drawn from the customer's lots. Returns the value.
     */
    public static function redeem(Sale $sale, int $points, ?int $userId, float $alreadyPaid): float
    {
        $shop = Shop::findOrFail($sale->shop_id);

        if (! self::activeFor($shop)) {
            throw ValidationException::withMessages(['loyaltyPoints' => 'This shop isn\'t giving loyalty points.']);
        }

        if ($sale->customer_id === null) {
            throw ValidationException::withMessages(['loyaltyPoints' => 'Choose the customer whose points are being used.']);
        }

        if ($points < max(1, (int) $shop->loyalty_min_redeem)) {
            throw ValidationException::withMessages(['loyaltyPoints' => 'At least '.max(1, (int) $shop->loyalty_min_redeem).' points have to be used at a time.']);
        }

        $value = self::valueOf($shop, $points);

        if (round($value + $alreadyPaid, 2) > round((float) $sale->total, 2)) {
            throw ValidationException::withMessages(['loyaltyPoints' => 'The points (Rs '.number_format($value, 2).') and what is paid can\'t add up to more than the sale.']);
        }

        $payment = $sale->payments()->create([
            'shop_id' => $sale->shop_id,
            'user_id' => $userId,
            'amount' => $value,
            'payment_date' => now()->toDateString(),
            'payment_method' => SalePaymentMethod::LoyaltyPoints->value,
        ]);

        self::takeOut((int) $sale->customer_id, $points, 0, [
            'shop_id' => $sale->shop_id,
            'branch_id' => $sale->branch_id,
            'user_id' => $userId,
            'type' => LoyaltyEntryType::Redeem,
            'entry_date' => BatchExpiry::today(),
            'sale_id' => $sale->id,
            'sale_payment_id' => $payment->id,
        ], strict: true);

        return $value;
    }

    /** The points a sale should have given, at $rate rupees a point. */
    public static function pointsEarnedBy(Sale $sale, float $rate): int
    {
        if ($sale->isCancelled() || $sale->customer_id === null || $rate <= 0) {
            return 0;
        }

        $notMoney = array_map(fn (SalePaymentMethod $method) => $method->value, self::NOT_MONEY);
        $paidOtherwise = (float) $sale->payments()->whereIn('payment_method', $notMoney)->sum('amount');
        $returned = (float) SaleReturn::withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->where('status', RecordStatus::Active->value)
            ->sum('value_total');
        $eligible = round((float) $sale->total - $paidOtherwise - $returned, 2);

        return $eligible > 0 ? (int) floor($eligible / $rate + 1e-9) : 0;
    }

    /**
     * Brings what a sale has given in step with what it should give now. A
     * customer it no longer belongs to has their points taken back. With
     * loyalty off, a sale gives nothing new, but can still take back.
     */
    public static function syncForSale(Sale $sale, ?int $userId = null): void
    {
        $entries = LoyaltyEntry::withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->where('status', RecordStatus::Active->value)
            ->whereIn('type', [LoyaltyEntryType::Earn->value, LoyaltyEntryType::TakeBack->value])
            ->get();
        $shop = Shop::find($sale->shop_id);
        $active = self::activeFor($shop);

        if ($entries->isEmpty() && (! $active || $sale->customer_id === null)) {
            return;
        }

        DB::transaction(function () use ($sale, $entries, $shop, $active, $userId) {
            $rate = (float) ($entries->firstWhere('type', LoyaltyEntryType::Earn)?->rate ?? $shop->loyalty_rupees_per_point);
            $given = $entries->groupBy('customer_id')->map(fn ($group) => (int) $group->sum('sale_points'));
            $target = self::pointsEarnedBy($sale, $rate);
            $today = BatchExpiry::today();

            foreach ($given as $customerId => $points) {
                if ((int) $customerId !== (int) $sale->customer_id && $points > 0) {
                    self::takeBack($sale, (int) $customerId, $points, $userId, $today);
                }
            }

            if ($sale->customer_id === null) {
                return;
            }

            $difference = $target - ($given->get($sale->customer_id) ?? 0);

            if ($difference > 0 && $active) {
                $date = $entries->isEmpty() ? $sale->created_at->toDateString() : $today;
                $days = $shop->loyalty_expiry_days;

                LoyaltyEntry::create([
                    'shop_id' => $sale->shop_id,
                    'branch_id' => $sale->branch_id,
                    'customer_id' => $sale->customer_id,
                    'user_id' => $userId,
                    'type' => LoyaltyEntryType::Earn,
                    'points' => $difference,
                    'remaining' => $difference,
                    'sale_points' => $difference,
                    'rate' => $rate,
                    'expires_on' => $days ? CarbonImmutable::parse($date)->addDays((int) $days)->toDateString() : null,
                    'entry_date' => $date,
                    'sale_id' => $sale->id,
                ]);
            } elseif ($difference < 0) {
                self::takeBack($sale, (int) $sale->customer_id, -$difference, $userId, $today);
            }
        });
    }

    /** The sale is cancelled: points it used go back to the customer, and what it earned is taken back. */
    public static function cancelledWith(Sale $sale, ?int $userId): void
    {
        $redemptions = LoyaltyEntry::withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->where('type', LoyaltyEntryType::Redeem->value)
            ->where('status', RecordStatus::Active->value)
            ->get();

        foreach ($redemptions as $entry) {
            self::cancel($entry, $userId, 'Sale '.$sale->invoiceNumber().' cancelled');
        }

        self::syncForSale($sale, $userId);
    }

    /**
     * Writes off whatever is left of points past their expiry date: one
     * entry per lot, dated the day after it expired.
     */
    public static function expireDue(?string $today = null, ?int $shopId = null): int
    {
        $today ??= BatchExpiry::today();
        $count = 0;

        $ids = LoyaltyEntry::withoutGlobalScopes()
            ->where('type', LoyaltyEntryType::Earn->value)
            ->where('status', RecordStatus::Active->value)
            ->where('remaining', '>', 0)
            ->whereNotNull('expires_on')
            ->where('expires_on', '<', $today)
            ->when($shopId, fn ($query) => $query->where('shop_id', $shopId))
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count) {
                $lot = LoyaltyEntry::withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();

                if ($lot === null || $lot->isCancelled() || $lot->remaining <= 0) {
                    return;
                }

                $entry = LoyaltyEntry::create([
                    'shop_id' => $lot->shop_id,
                    'branch_id' => $lot->branch_id,
                    'customer_id' => $lot->customer_id,
                    'type' => LoyaltyEntryType::Expire,
                    'points' => -$lot->remaining,
                    'entry_date' => $lot->expires_on->copy()->addDay()->toDateString(),
                ]);

                LoyaltyDraw::create(['shop_id' => $lot->shop_id, 'entry_id' => $entry->id, 'earn_id' => $lot->id, 'points' => $lot->remaining]);
                $lot->update(['remaining' => 0]);
                $count++;
            });
        }

        return $count;
    }

    /** Undoes a redemption, expiry or take-back: its points go back to the lots they came from. */
    public static function cancel(LoyaltyEntry $entry, ?int $userId, ?string $reason = null): void
    {
        DB::transaction(function () use ($entry, $userId, $reason) {
            $entry = LoyaltyEntry::withoutGlobalScopes()->whereKey($entry->id)->lockForUpdate()->firstOrFail();

            if ($entry->isCancelled() || ! $entry->type->draws()) {
                return;
            }

            foreach ($entry->draws()->get() as $draw) {
                LoyaltyEntry::withoutGlobalScopes()->whereKey($draw->earn_id)->lockForUpdate()->firstOrFail()->increment('remaining', $draw->points);
            }

            $entry->update([
                'status' => RecordStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => filled($reason) ? mb_substr($reason, 0, 255) : null,
            ]);
        });
    }

    /** Takes back what a sale gave a customer, as far as they still have it: this sale's own points first. */
    protected static function takeBack(Sale $sale, int $customerId, int $points, ?int $userId, string $today): void
    {
        self::takeOut($customerId, $points, -$points, [
            'shop_id' => $sale->shop_id,
            'branch_id' => $sale->branch_id,
            'user_id' => $userId,
            'type' => LoyaltyEntryType::TakeBack,
            'entry_date' => $today,
            'sale_id' => $sale->id,
        ], strict: false, preferSaleId: $sale->id);
    }

    /** Active, unexpired lots with something left: soonest expiry first, never-expiring last. */
    protected static function lots(int $customerId, string $today): Builder
    {
        return LoyaltyEntry::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->where('type', LoyaltyEntryType::Earn->value)
            ->where('status', RecordStatus::Active->value)
            ->where('remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', $today))
            ->orderByRaw('expires_on IS NULL')
            ->orderBy('expires_on')
            ->orderBy('id');
    }

    /**
     * One entry taking $points out of the customer's lots. Strict: refused
     * unless they have them all. Otherwise it takes what there is, and the
     * entry records how much it took.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected static function takeOut(int $customerId, int $points, int $salePoints, array $attributes, bool $strict, ?int $preferSaleId = null): LoyaltyEntry
    {
        return DB::transaction(function () use ($customerId, $points, $salePoints, $attributes, $strict, $preferSaleId) {
            $lots = self::lots($customerId, BatchExpiry::today())->lockForUpdate()->get();

            if ($preferSaleId !== null) {
                $lots = $lots->sortBy(fn (LoyaltyEntry $lot) => $lot->sale_id === $preferSaleId ? 0 : 1)->values();
            }

            $available = (int) $lots->sum('remaining');

            if ($strict && $points > $available) {
                throw ValidationException::withMessages(['loyaltyPoints' => 'Only '.$available.' points can be used.']);
            }

            $taking = min($points, $available);
            $entry = LoyaltyEntry::create($attributes + [
                'customer_id' => $customerId,
                'points' => -$taking,
                'sale_points' => $salePoints,
                'note' => $taking < $points ? ($points - $taking).' points had already been used' : null,
            ]);
            $left = $taking;

            foreach ($lots as $lot) {
                if ($left <= 0) {
                    break;
                }

                $take = min($left, $lot->remaining);
                $lot->update(['remaining' => $lot->remaining - $take]);
                LoyaltyDraw::create(['shop_id' => $entry->shop_id, 'entry_id' => $entry->id, 'earn_id' => $lot->id, 'points' => $take]);
                $left -= $take;
            }

            return $entry;
        });
    }
}
