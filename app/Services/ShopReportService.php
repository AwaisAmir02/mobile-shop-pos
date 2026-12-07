<?php

namespace App\Services;

use App\Enums\QuantityUnit;
use App\Models\BalanceLoad;
use App\Models\BillPayment;
use App\Models\Expense;
use App\Models\MainCategory;
use App\Models\NadraVerification;
use App\Models\Repair;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\SimSale;
use App\Models\Branch;
use App\Models\StockIn;
use App\Models\WalletLoad;
use App\Support\BranchContext;
use App\Support\Quantity;
use Carbon\Carbon;

class ShopReportService
{
    /**
     * With no $branchId the figures follow the branch switcher (all
     * branches when nothing is picked, which is exactly the single-branch
     * output); with one, they cover only that branch.
     */
    public function summary(Shop $shop, Carbon $start, Carbon $end, ?int $branchId = null): array
    {
        if ($branchId !== null) {
            return BranchContext::current()->forBranch($branchId, fn () => $this->summary($shop, $start, $end));
        }

        MainCategory::ensureDefaultsExist($shop->id);

        $salesQuery = fn () => Sale::where('shop_id', $shop->id)->whereBetween('created_at', [$start, $end]);

        $saleItemsQuery = fn () => SaleItem::where('shop_id', $shop->id)
            ->whereHas('sale', fn ($query) => $query->whereBetween('created_at', [$start, $end]));

        $totalRevenue = (float) $salesQuery()->sum('total');
        // Counted on the day the goods came back; the sale's own figures stay as they were.
        $totalReturns = (float) \App\Models\SaleReturn::where('shop_id', $shop->id)
            ->whereBetween('return_date', [$start->toDateString(), $end->toDateString()])
            ->sum('value_total');
        $invoiceDiscount = (float) $salesQuery()->sum('discount_amount');
        $itemDiscount = (float) $saleItemsQuery()->sum('discount_amount');

        $categoryRows = $saleItemsQuery()
            ->selectRaw("product_type, SUM(line_total) as revenue, SUM(CASE WHEN unit = 'piece' THEN quantity ELSE 0 END) as units")
            ->groupBy('product_type')
            ->get()
            ->keyBy('product_type');

        // Piece counts stay piece counts; weight, volume and length sit beside them, per unit.
        $soldByUnit = $this->measuredTotals($saleItemsQuery());

        $categories = MainCategory::where('shop_id', $shop->id)->orderBy('name')->get()
            ->map(fn (MainCategory $category) => [
                'slug' => $category->slug,
                'label' => $category->name,
                'revenue' => (float) ($categoryRows->get($category->slug)->revenue ?? 0),
                'units' => (int) ($categoryRows->get($category->slug)->units ?? 0),
            ]);

        // Services, memberships and package sessions on the bill (Services group), and school fees
        // on fee vouchers (Education group), only once there are any.
        foreach (['service' => 'Services', 'membership' => 'Memberships & packages', 'fee' => 'Fees'] as $kind => $label) {
            if ($categoryRows->has($kind)) {
                $categories->push(['slug' => $kind, 'label' => $label, 'revenue' => (float) $categoryRows->get($kind)->revenue, 'units' => (int) $categoryRows->get($kind)->units]);
            }
        }

        // SIM is no longer a product type, but old sales of one still belong in the breakdown.
        if ($categoryRows->has('sim')) {
            $categories->push([
                'slug' => 'sim',
                'label' => 'SIM / eSIM (Legacy)',
                'revenue' => (float) $categoryRows->get('sim')->revenue,
                'units' => (int) $categoryRows->get('sim')->units,
            ]);
        }

        $balanceLoadsQuery = fn () => BalanceLoad::where('shop_id', $shop->id)->whereBetween('created_at', [$start, $end]);

        $totalBalanceLoaded = (float) $balanceLoadsQuery()->sum('amount');
        $totalBalanceLoadFees = (float) $balanceLoadsQuery()->sum('fee') - (float) $balanceLoadsQuery()->sum('discount');

        $walletCashInQuery = fn () => WalletLoad::where('shop_id', $shop->id)->where('direction', 'cash_in')->whereBetween('created_at', [$start, $end]);
        $walletCashOutQuery = fn () => WalletLoad::where('shop_id', $shop->id)->where('direction', 'cash_out')->whereBetween('created_at', [$start, $end]);

        $totalWalletCashInAmount = (float) $walletCashInQuery()->sum('amount');
        $totalWalletCashInFees = (float) $walletCashInQuery()->sum('fee') - (float) $walletCashInQuery()->sum('discount');
        $totalWalletCashOutAmount = (float) $walletCashOutQuery()->sum('amount');
        $totalWalletCashOutFees = (float) $walletCashOutQuery()->sum('fee') - (float) $walletCashOutQuery()->sum('discount');

        // Fees are commission in either direction, so unlike the amounts above they can be summed.
        $totalWalletLoadFees = $totalWalletCashInFees + $totalWalletCashOutFees;

        $totalExpenses = (float) Expense::where('shop_id', $shop->id)
            ->whereBetween('expense_date', [$start->toDateString(), $end->toDateString()])
            ->sum('amount');

        $stockInQuery = fn () => StockIn::where('shop_id', $shop->id)
            ->inCurrentBranch()
            ->received()
            ->whereBetween('stock_date', [$start->toDateString(), $end->toDateString()]);

        $totalStockInUnits = (int) $stockInQuery()->where('unit', QuantityUnit::Piece->value)->sum('quantity');
        $stockInByUnit = $this->measuredTotals($stockInQuery());

        $simSalesQuery = fn () => SimSale::where('shop_id', $shop->id)->whereBetween('created_at', [$start, $end]);

        $totalSimSalesSold = (int) $simSalesQuery()->count();
        $totalSimSaleRevenue = (float) $simSalesQuery()->sum('total');

        $billPaymentsQuery = fn () => BillPayment::where('shop_id', $shop->id)->whereBetween('created_at', [$start, $end]);

        $totalBillsCollected = (float) $billPaymentsQuery()->sum('amount');
        $totalBillsFeeRevenue = (float) $billPaymentsQuery()->sum('fee') - (float) $billPaymentsQuery()->sum('discount');

        $totalRepairsRevenue = (float) Repair::where('shop_id', $shop->id)
            ->whereBetween('created_at', [$start, $end])
            ->sum('total');

        $nadraVerificationsQuery = fn () => NadraVerification::where('shop_id', $shop->id)->whereBetween('created_at', [$start, $end]);

        $totalNadraVerifications = (int) $nadraVerificationsQuery()->count();
        $totalNadraRevenue = (float) $nadraVerificationsQuery()->sum('total');

        return [
            'totalRevenue' => $totalRevenue,
            'totalReturns' => $totalReturns,
            'netSales' => $totalRevenue - $totalReturns,
            'totalDiscount' => $invoiceDiscount + $itemDiscount,
            'categories' => $categories,
            'totalItemsSold' => (int) $categories->sum('units'),
            'soldByUnit' => $soldByUnit,
            'stockInByUnit' => $stockInByUnit,
            'totalBalanceLoaded' => $totalBalanceLoaded,
            'totalBalanceLoadFees' => $totalBalanceLoadFees,
            'totalWalletCashInAmount' => $totalWalletCashInAmount,
            'totalWalletCashInFees' => $totalWalletCashInFees,
            'totalWalletCashOutAmount' => $totalWalletCashOutAmount,
            'totalWalletCashOutFees' => $totalWalletCashOutFees,
            'totalWalletLoadFees' => $totalWalletLoadFees,
            'totalExpenses' => $totalExpenses,
            'totalStockInUnits' => $totalStockInUnits,
            'totalSimSalesSold' => $totalSimSalesSold,
            'totalSimSaleRevenue' => $totalSimSaleRevenue,
            'totalBillsCollected' => $totalBillsCollected,
            'totalBillsFeeRevenue' => $totalBillsFeeRevenue,
            'totalRepairsRevenue' => $totalRepairsRevenue,
            'totalNadraVerifications' => $totalNadraVerifications,
            'totalNadraRevenue' => $totalNadraRevenue,
            // Returns are counted on the day the goods came back.
            'netSummary' => $totalRevenue - $totalExpenses - $totalReturns,
        ];
    }

    /** @return array<string, int|float> unit value => total, for everything not sold by the piece */
    protected function measuredTotals($query): array
    {
        return $query->where('unit', '!=', QuantityUnit::Piece->value)
            ->selectRaw('unit as unit_value, SUM(quantity) as total')
            ->groupBy('unit')
            ->toBase()
            ->pluck('total', 'unit_value')
            ->map(fn ($total) => Quantity::normalize($total))
            ->all();
    }

    /**
     * One summary per active branch, plus the all-branches total, for the
     * owner's consolidated comparison.
     *
     * @return array{branches: array<int, array{branch: Branch, summary: array}>, total: array}
     */
    public function byBranch(Shop $shop, Carbon $start, Carbon $end): array
    {
        $context = BranchContext::current();

        return [
            'branches' => $context->branchesFor($shop->id)
                ->map(fn (Branch $branch) => ['branch' => $branch, 'summary' => $this->summary($shop, $start, $end, $branch->id)])
                ->all(),
            'total' => $context->forBranch(null, fn () => $this->summary($shop, $start, $end)),
        ];
    }

    public function revenueTrend(Shop $shop, string $periodType): array
    {
        $buckets = match ($periodType) {
            'year' => 6,
            'month' => 12,
            default => 14,
        };

        $points = [];

        for ($i = $buckets - 1; $i >= 0; $i--) {
            [$start, $end, $label] = match ($periodType) {
                'year' => [
                    now()->subYears($i)->startOfYear(),
                    now()->subYears($i)->endOfYear(),
                    now()->subYears($i)->format('Y'),
                ],
                'month' => [
                    now()->subMonthsNoOverflow($i)->startOfMonth(),
                    now()->subMonthsNoOverflow($i)->endOfMonth(),
                    now()->subMonthsNoOverflow($i)->format('M Y'),
                ],
                default => [
                    now()->subDays($i)->startOfDay(),
                    now()->subDays($i)->endOfDay(),
                    now()->subDays($i)->format('d M'),
                ],
            };

            $revenue = (float) Sale::where('shop_id', $shop->id)
                ->whereBetween('created_at', [$start, $end])
                ->sum('total');

            $points[] = ['label' => $label, 'value' => $revenue];
        }

        return $points;
    }
}
