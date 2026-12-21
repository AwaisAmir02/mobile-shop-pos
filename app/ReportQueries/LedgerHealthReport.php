<?php

namespace App\ReportQueries;

use App\Actions\OwnerMoney;
use App\Actions\ShipperPayouts;
use App\Enums\RecordStatus;
use App\Enums\SaleStatus;
use App\Enums\UdhaarTransactionType;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerOpening;
use App\Models\LedgerBaseline;
use App\Models\LedgerOutbox;
use App\Models\Shop;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * Proves the ledger against the numbers the shop already trusts. Records is what
 * today's screens say. Explained is a known way they differ, such as an
 * overpayment, which the screens floor at zero and the ledger keeps. What's left
 * should be nothing, or a few paise of unit-cost rounding on Inventory.
 */
class LedgerHealthReport
{
    public const INVENTORY_ROUNDING_TOLERANCE = 1.0;

    /** @var array<string, string> table => the column holding what's charged */
    protected const MODULES = ['wallet_loads' => 'total', 'balance_loads' => 'total', 'bill_payments' => 'total', 'sim_sales' => 'total', 'repairs' => 'total', 'nadra_verifications' => 'total', 'service_payments' => 'amount'];

    public function __construct(protected Shop $shop) {}

    /** @return array<int, array{label: string, ledger: float, records: float, explained: float, unexplained: float, note: string}> */
    public function checks(): array
    {
        return [
            $this->receivable(),
            $this->payable(),
            $this->inventory(),
            $this->netSales(),
            $this->costOfSales(),
            $this->employeeAdvances(),
            $this->withholdings(),
            $this->storeCredit(),
            // Only a courier with COD parcels.
            ...(DB::table('consignments')->where('shop_id', $this->shop->id)->where('status', 'delivered')->where('cod_amount', '>', 0)->exists() ? $this->courierCod() : []),
            // Only a courier with franchises.
            ...(DB::table('franchise_entries')->where('shop_id', $this->shop->id)->exists() ? [$this->franchiseShares()] : []),
            // Only a shop that has moved stock between branches: every other shop's list stays as it was.
            ...(DB::table('stock_transfers')->where('shop_id', $this->shop->id)->where('status', '!=', 'draft')->exists() ? [$this->stockInTransit()] : []),
        ];
    }

    /** Courier group: cash still with riders, and cash owed to shippers. */
    protected function courierCod(): array
    {
        $parcels = fn () => DB::table('consignments')->where('shop_id', $this->shop->id)->where('status', 'delivered')->where('cod_amount', '>', 0);

        return [
            $this->check('COD not handed in yet', $this->ledgerBalance(Chart::COD_TO_HAND_IN), (float) $parcels()->whereNull('cod_deposit_id')->sum('cod_amount'), 0.0, 'What riders still have to hand in, on COD Cash.'),
            $this->check('COD owed to shippers', -$this->ledgerBalance(Chart::COD_OWED), (float) $parcels()->whereNull('shipper_payout_id')->sum('cod_amount'), 0.0, 'Collected and not paid out yet, before charges and tax.'),
        ];
    }

    /** Courier Network: the same balance the Franchises screen shows, added up over all of them. */
    protected function franchiseShares(): array
    {
        return $this->check('Owed to franchises', -$this->ledgerBalance(Chart::FRANCHISE_OWED), (float) DB::table('franchise_entries')->where('shop_id', $this->shop->id)->whereNull('cancelled_at')->sum('amount'), 0.0, 'Shares earned and corrections, less what was paid, on Franchises.');
    }

    /** Round B: what is on its way between branches, at the cost it left with. */
    protected function stockInTransit(): array
    {
        $onItsWay = DB::table('stock_transfer_slices')
            ->join('stock_transfer_lines', 'stock_transfer_lines.id', '=', 'stock_transfer_slices.stock_transfer_line_id')
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lines.stock_transfer_id')
            ->where('stock_transfers.shop_id', $this->shop->id)
            ->where('stock_transfers.status', 'sent')
            ->whereNotNull('stock_transfer_slices.cost_price')
            ->get(['stock_transfer_slices.cost_price', 'stock_transfer_slices.quantity'])
            ->sum(fn ($slice) => Quantity::money($slice->cost_price, $slice->quantity));

        return $this->check('Stock in transit', $this->ledgerBalance(Chart::STOCK_IN_TRANSIT), $onItsWay, 0.0, 'Transfers sent and not yet received, at the cost of the batches they left.');
    }

    public function isHealthy(): bool
    {
        return collect($this->checks())->every(fn (array $check) => abs($check['unexplained']) <= ($check['tolerance'] ?? 0.0));
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $outbox = LedgerOutbox::where('shop_id', $this->shop->id);

        return [
            'waiting' => (clone $outbox)->count(),
            'failed' => (clone $outbox)->where('attempts', '>', 0)->count(),
            'lines_with_no_cost' => DB::table('sale_items')->where('shop_id', $this->shop->id)->whereNull('cost_price')->count(),
        ];
    }

    protected function ledgerBalance(string ...$codes): float
    {
        $paise = DB::table('ledger_lines')
            ->join('ledger_entries', 'ledger_entries.id', '=', 'ledger_lines.ledger_entry_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->where('ledger_entries.shop_id', $this->shop->id)
            ->where('ledger_entries.epoch', $this->shop->ledger_epoch)
            ->whereIn('ledger_accounts.code', $codes)
            ->sum('ledger_lines.amount_paise');

        return round((float) $paise / 100, 2);
    }

    protected function check(string $label, float $ledger, float $records, float $explained, string $note, float $tolerance = 0.0): array
    {
        return [
            'label' => $label,
            'ledger' => round($ledger, 2),
            'records' => round($records, 2),
            'explained' => round($explained, 2),
            'unexplained' => round($ledger - $records - $explained, 2),
            'note' => $note,
            'tolerance' => $tolerance,
        ];
    }

    /** @return array{0: float, 1: float} what the screens say is owed, and how far the plain sum differs */
    protected function moduleDues(): array
    {
        $owed = 0.0;
        $explained = 0.0;

        foreach (self::MODULES as $table => $totalColumn) {
            $rows = DB::table($table)->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)
                ->when($table === 'wallet_loads', fn ($query) => $query->where(fn ($q) => $q->where('direction', 'cash_in')->orWhere('excluded_from_dues', false)))
                ->get([$totalColumn.' as total', 'amount_paid', 'payment_status']);

            foreach ($rows as $row) {
                $screens = $row->payment_status === 'paid' ? 0.0 : max(0.0, (float) $row->total - (float) $row->amount_paid);
                $owed += $screens;
                $explained += (float) $row->total - (float) $row->amount_paid - $screens;
            }
        }

        return [$owed, $explained];
    }

    protected function receivable(): array
    {
        $paidBySale = DB::table('sale_payments')->where('shop_id', $this->shop->id)->groupBy('sale_id')->selectRaw('sale_id, SUM(amount) as paid')->pluck('paid', 'sale_id');
        $returnedBySale = DB::table('sale_returns')->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)->groupBy('sale_id')->selectRaw('sale_id, SUM(due_reduction) as returned')->pluck('returned', 'sale_id');
        $owed = 0.0;
        $overpaid = 0.0;

        foreach (DB::table('sales')->where('shop_id', $this->shop->id)->where('status', '!=', SaleStatus::Cancelled->value)->get(['id', 'total']) as $sale) {
            $balance = (float) $sale->total - (float) ($paidBySale[$sale->id] ?? 0) - (float) ($returnedBySale[$sale->id] ?? 0);
            $balance > 0 ? $owed += $balance : $overpaid += $balance;
        }

        $udhaar = DB::table('udhaar_transactions')->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)->get(['type', 'amount'])
            ->sum(fn ($row) => in_array($row->type, [UdhaarTransactionType::Given->value, UdhaarTransactionType::RepaymentReversal->value], true) ? (float) $row->amount : -(float) $row->amount);

        $manual = (float) DB::table('party_ledger_entries')->where('shop_id', $this->shop->id)->whereNotNull('customer_id')->where('status', '!=', RecordStatus::Cancelled->value)
            ->selectRaw("SUM(CASE WHEN direction = 'debit' THEN amount ELSE -amount END) as net")->value('net');

        [$moduleOwed, $moduleExplained] = $this->moduleDues();

        return $this->check('Customers owe', $this->ledgerBalance(Chart::RECEIVABLE), $owed + $udhaar + $manual + $moduleOwed, $overpaid + $moduleExplained, 'Sales, counter services, udhaar and party ledger balances. Overpayments count against the customer here.');
    }

    protected function payable(): array
    {
        $paidByRow = DB::table('stock_in_payments')->where('shop_id', $this->shop->id)->groupBy('stock_in_id')->selectRaw('stock_in_id, SUM(amount) as paid')->pluck('paid', 'stock_in_id');
        $owed = 0.0;
        $explained = 0.0;

        // A bakery's or factory's own production was never bought, so nobody is owed for it;
        // job work (Company group P2) owes the job worker their charge, on a batch with a vendor.
        // Round B: a branch's opening stock and a batch a transfer split off were never bought either.
        foreach (DB::table('stock_ins')->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)->whereNull('origin')->where(fn ($q) => $q->whereNull('production_run_id')->orWhereNotNull('vendor_id'))->get(['id', 'total_cost', 'amount_paid', 'payment_status']) as $row) {
            $screens = $row->payment_status === 'paid' ? 0.0 : max(0.0, (float) ($row->total_cost ?? 0) - (float) $row->amount_paid);
            $ledger = (float) ($row->total_cost ?? 0) - (float) ($paidByRow[$row->id] ?? 0);
            $owed += $screens;
            $explained += $ledger - $screens;
        }

        $manual = (float) DB::table('party_ledger_entries')->where('shop_id', $this->shop->id)->whereNotNull('vendor_id')->where('status', '!=', RecordStatus::Cancelled->value)
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END) as net")->value('net');

        return $this->check('Vendors are owed', -$this->ledgerBalance(Chart::PAYABLE), $owed + $manual, $explained, 'Stock In balances and party ledger entries. Overpayments and batches with no cost are floored at zero on the screens.');
    }

    protected function inventory(): array
    {
        return $this->check('Inventory at cost', $this->ledgerBalance(Chart::INVENTORY), LedgerOpening::inventoryValue($this->shop->id), 0.0, 'Batches at their cost, and stock no batch covers at the product\'s cost. Rounding a billed total into a unit cost can leave a few paise.', self::INVENTORY_ROUNDING_TOLERANCE);
    }

    /** The cross-check with the Gross Profit report: both come from the cost frozen on each sale line. */
    protected function costOfSales(): array
    {
        $startDate = $this->shop->ledger_started_at->toDateString();

        $cost = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.shop_id', $this->shop->id)
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->whereDate('sales.created_at', '>=', $startDate)
            ->whereNotNull('sale_items.cost_price')
            ->get(['sale_items.cost_price', 'sale_items.quantity', 'sale_items.line_cost'])
            // A recipe line (Food group) keeps its exact cost; every other line is unit cost x quantity.
            ->sum(fn ($item) => $item->line_cost !== null ? (float) $item->line_cost : Quantity::money($item->cost_price, $item->quantity));

        $alreadyInOpening = LedgerBaseline::where('shop_id', $this->shop->id)->where('epoch', $this->shop->ledger_epoch)->where('source_type', 'sale')
            ->whereIn('source_id', DB::table('sales')->where('shop_id', $this->shop->id)->whereDate('created_at', '>=', $startDate)->select('id'))
            ->get()
            ->sum(fn (LedgerBaseline $baseline) => collect($baseline->lines)->where('account', Chart::COGS)->sum('paise'));

        // Goods back on the shelf from a return take their cost back out.
        $returned = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->where('sale_returns.shop_id', $this->shop->id)
            ->where('sale_returns.status', '!=', RecordStatus::Cancelled->value)
            ->where('sale_returns.return_date', '>=', $startDate)
            ->where('sale_return_items.restocked', true)
            ->whereNotNull('sale_return_items.cost_price')
            ->get(['sale_return_items.cost_price', 'sale_return_items.quantity'])
            ->sum(fn ($item) => Quantity::money($item->cost_price, $item->quantity));

        $returnedInOpening = LedgerBaseline::where('shop_id', $this->shop->id)->where('epoch', $this->shop->ledger_epoch)->where('source_type', 'sale_return')
            ->whereIn('source_id', DB::table('sale_returns')->where('shop_id', $this->shop->id)->where('return_date', '>=', $startDate)->select('id'))
            ->get()
            ->sum(fn (LedgerBaseline $baseline) => collect($baseline->lines)->where('account', Chart::COGS)->sum('paise'));

        return $this->check('Cost of goods sold since the start', $this->ledgerBalance(Chart::COGS), $cost - $returned - ($alreadyInOpening + $returnedInOpening) / 100, 0.0, 'The same cost the Gross Profit report uses, frozen on each sale line, less what returns put back on the shelf.');
    }

    protected function employeeAdvances(): array
    {
        $balance = DB::table('employee_advances')->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)
            ->selectRaw("SUM(CASE WHEN type = 'given' THEN amount ELSE -amount END) as net")->value('net');

        return $this->check('Employee advances owed', $this->ledgerBalance(Chart::EMPLOYEE_ADVANCES), (float) $balance, 0.0, 'What staff still owe on the Advances screen.');
    }

    protected function withholdings(): array
    {
        // A courier's tax withheld from shippers is held in the same account.
        $tax = ShipperPayouts::taxHeld($this->shop->id);
        $held = round(OwnerMoney::withheldBalance($this->shop->id) + $tax, 2);

        return $this->check('Salary amounts held', -$this->ledgerBalance(Chart::WITHHOLDINGS), $held, 0.0, 'Held for someone else on paid payslips, less what has been paid over.'.($tax != 0.0 ? ' Includes the tax withheld from shippers.' : ''));
    }

    protected function storeCredit(): array
    {
        $held = (float) DB::table('store_credit_entries')->where('shop_id', $this->shop->id)->where('status', '!=', RecordStatus::Cancelled->value)->sum('amount');

        return $this->check('Store credit customers hold', -$this->ledgerBalance(Chart::CUSTOMER_CREDIT), $held, 0.0, 'Issued on returns, less what was spent, cashed out or expired.');
    }

    protected function netSales(): array
    {
        $startDate = $this->shop->ledger_started_at->toDateString();
        // A tip (Food group) is in the total but is the staff's, held apart until their payslip pays it.
        $total = (float) DB::table('sales')->where('shop_id', $this->shop->id)->where('status', '!=', SaleStatus::Cancelled->value)->whereDate('created_at', '>=', $startDate)->sum(DB::raw('total - tip_amount'));

        // Sales made earlier on the start day are in the opening position, not posted.
        $alreadyInOpening = LedgerBaseline::where('shop_id', $this->shop->id)->where('epoch', $this->shop->ledger_epoch)->where('source_type', 'sale')
            ->whereIn('source_id', DB::table('sales')->where('shop_id', $this->shop->id)->whereDate('created_at', '>=', $startDate)->select('id'))
            ->get()
            ->sum(fn (LedgerBaseline $baseline) => collect($baseline->lines)->whereIn('account', [Chart::SALES, Chart::DISCOUNTS, Chart::DELIVERY_INCOME, Chart::SERVICE_SALES, Chart::FEE_INCOME, Chart::SERVICE_CHARGE_INCOME, Chart::SALES_TAX_PAYABLE])->sum('paise'));

        // A delivery charge (O2) and services on the bill are part of the sale's total, on their own income lines.
        return $this->check('Sales since the start, after discounts', -$this->ledgerBalance(Chart::SALES, Chart::DISCOUNTS, Chart::DELIVERY_INCOME, Chart::SERVICE_SALES, Chart::FEE_INCOME, Chart::SERVICE_CHARGE_INCOME, Chart::SALES_TAX_PAYABLE), $total + $alreadyInOpening / 100, 0.0, 'Excludes changes to older sales, which go to Prior Period.');
    }
}
