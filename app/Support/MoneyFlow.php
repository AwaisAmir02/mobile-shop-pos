<?php

namespace App\Support;

use App\Enums\RemittanceStatus;
use App\Enums\ShopTerm;
use App\Enums\WalletLoadDirection;
use App\Models\Branch;
use App\Models\CodRemittance;
use App\Models\MoneyEntry;
use App\Models\ShopAccount;
use App\Services\Billing\Entitlements;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cash & Balances: every movement of money through the shop's cash and its
 * accounts, worked out from the records that already hold it. Read-only:
 * it changes no total, due or posting anywhere else.
 *
 * Buckets: "cash:{branch}" (cash in hand at a branch), "account:{id}" (a shop
 * account: bank, JazzCash, Easypaisa, a cash drawer) and "unrecorded" (money
 * that moved but nobody said whether it was cash or an account; it's shown,
 * never added to a balance).
 *
 * Sources and their sign (+ money in, − money out):
 * - Sales: each sale payment, on its date. Cancelled sales are left out.
 * - Refunds: money handed back on a return, on the return's date, from the
 *   cash or account it was paid out of (−). Cancelled returns are left out.
 * - Store credit paid out: a customer's credit handed over as money (−), its
 *   own source so it's never mistaken for a return's refund.
 * - Udhaar: Given −, Repayment +, reversals the other way; only when cash
 *   or an account was picked (a Given can be goods, not money).
 * - Counter services (repair, bill, wallet/balance load, SIM, NADRA, service):
 *   each dated customer payment; any older paid amount without one counts on
 *   the record's day (a Wallet Load's way is known, the rest is not recorded).
 * - Wallet Load: Cash In sends the amount out of its account; Cash Out hands
 *   the amount out of cash. Bills: the bill amount leaves the "Send From" account.
 * - Vendor payments (Stock In), Expenses (salary and advance write-off lines
 *   excluded: payroll counts once, as the payslip), Payslips (net pay),
 *   employee advances given/repaid, owner withdrawals, withholding payments.
 * - Landed charges (Company group P2): duty, clearing and freight paid to land
 *   an import, from cash or the account it was paid from (−).
 * - Exchange differences (Company group P2): the rupees a foreign-currency
 *   payment moved over or under what it settled at the bill's booked rate;
 *   the booked part is in Sales or Vendor payments, so the two add up to
 *   what really moved.
 * - COD (Courier group C3): a deposit brings in the full cash of its parcels,
 *   and a rider's shortage, or what a partner courier kept (an expense), goes back out as the advance against them, so the
 *   two come to what was counted; a payout sends a shipper their net. The
 *   charges taken off it are a sale paid by 'cod', where no money moves.
 * - A courier network's branch cash going to head office leaves the branch the
 *   day it is sent and reaches head office the day it is counted ('move').
 * - MoneyEntry: opening balances and count corrections ('entry', left out of
 *   in/out totals), and money moved between buckets ('move').
 */
class MoneyFlow
{
    /** Record types paid like counter services: document key => [table, total column]. */
    public const COUNTER = [
        'wallet_load' => ['wallet_loads', 'total', 'Wallet Load', 'WL-'],
        'balance_load' => ['balance_loads', 'total', 'Balance Load', 'BL-'],
        'bill_payment' => ['bill_payments', 'total', 'Bill', 'BP-'],
        'sim_sale' => ['sim_sales', 'total', 'SIM Sale', 'SS-'],
        'repair' => ['repairs', 'total', 'Repair', 'RP-'],
        'nadra_verification' => ['nadra_verifications', 'total', 'NADRA Verification', 'NV-'],
        'service_payment' => ['service_payments', 'amount', 'Service', 'SV-'],
    ];

    public const SOURCES = [
        'sale' => 'Sales',
        'refund' => 'Refunds',
        'credit' => 'Store credit paid out',
        'prepaid' => 'Deposits & gift vouchers',
        'cod' => 'COD handed in',
        'cod_payout' => 'COD paid to shippers',
        'udhaar' => 'Udhaar',
        'counter' => 'Counter services',
        'wallet' => 'Wallet Loads',
        'bill' => 'Bills paid',
        'vendor' => 'Vendor payments',
        'vendor_refund' => 'Money back from vendors',
        'landed' => 'Import charges',
        'fx' => 'Exchange differences',
        'expense' => 'Expenses',
        'payroll' => 'Payroll',
        'owner' => 'Owner money',
        'move' => 'Money moved',
        'entry' => 'Openings & count corrections',
    ];

    private ?int $mainBranchId = null;

    private ?array $buckets = null;

    /** @param  ?int  $onlyBranchId  that branch's cash and accounts and nothing else (a courier network's branch staff) */
    public function __construct(private readonly int $shopId, private readonly ?int $onlyBranchId = null) {}

    /**
     * Tables a cashier's shift can't be read from: they keep no user who recorded them.
     * Everything else a source reads has user_id and created_at.
     */
    private const NOT_BY_USER = ['exchange_differences'];

    /** @var array{0: int, 1: string, 2: string}|null a user and two UTC moments: only what they recorded in between */
    private ?array $window = null;

    /**
     * The same movements, narrowed to what one person recorded between two
     * moments, whatever date each record carries: a cashier's shift
     * (App\Actions\CashShifts). Read movements() with no dates on it.
     * A deposit's later refund keeps the person and time it was taken in.
     */
    public function recordedBy(int $userId, CarbonInterface $from, CarbonInterface $to): self
    {
        $flow = clone $this;
        $flow->window = [$userId, $from->copy()->utc()->toDateTimeString(), $to->copy()->utc()->toDateTimeString()];

        return $flow;
    }

    /** @return array<string, array{key: string, kind: string, label: string, sub: string, branch_id: ?int, account_id: ?int}> */
    public function buckets(): array
    {
        if ($this->buckets !== null) {
            return $this->buckets;
        }

        $branches = Branch::withoutGlobalScopes()->where('shop_id', $this->shopId)->orderByDesc('is_main')->orderBy('name')->get();
        $multi = $branches->count() > 1;
        $buckets = [];

        foreach ($branches as $branch) {
            $buckets['cash:'.$branch->id] = [
                'key' => 'cash:'.$branch->id,
                'kind' => 'cash',
                'label' => $multi ? 'Cash · '.$branch->name : 'Cash in hand',
                'sub' => 'Cash',
                'branch_id' => $branch->id,
                'account_id' => null,
            ];
        }

        foreach (ShopAccount::withoutGlobalScopes()->where('shop_id', $this->shopId)->with('branch')->orderBy('name')->get() as $account) {
            $buckets['account:'.$account->id] = [
                'key' => 'account:'.$account->id,
                'kind' => 'account',
                'label' => $account->name,
                'sub' => $account->branch ? $account->branch->name.' cash drawer' : $account->provider_type,
                'branch_id' => $account->branch_id,
                'account_id' => $account->id,
            ];
        }

        if ($this->onlyBranchId !== null) {
            $buckets = array_filter($buckets, fn (array $bucket) => $bucket['branch_id'] === $this->onlyBranchId);
        }

        return $this->buckets = $buckets;
    }

    /**
     * Every movement between two local dates (inclusive), oldest first.
     * Each: date (Y-m-d), bucket, amount (signed), source, label, link [route, param]|null.
     * With $salesByDay, one row per day and place for sales instead of one per payment: enough for a balance.
     */
    public function movements(?string $from = null, ?string $to = null, bool $salesByDay = false): Collection
    {
        $rows = collect()
            ->concat($salesByDay ? $this->salesByDay($to) : $this->sales($from, $to))
            ->concat($this->courierPayouts($from, $to))
            ->concat($this->codDeposits($from, $to))
            ->concat($this->codRemittances($from, $to))
            ->concat($this->shipperPayouts($from, $to))
            ->concat($this->refunds($from, $to))
            ->concat($this->creditCashOuts($from, $to))
            ->concat($this->prepaid($from, $to))
            ->concat($this->udhaar($from, $to))
            ->concat($this->counterPayments($from, $to))
            ->concat($this->walletPrincipal($from, $to))
            ->concat($this->billPrincipal($from, $to))
            ->concat($this->vendorPayments($from, $to))
            ->concat($this->vendorRefunds($from, $to))
            ->concat($this->landedCharges($from, $to))
            ->concat($this->exchangeDifferences($from, $to))
            ->concat($this->expenses($from, $to))
            ->concat($this->payroll($from, $to))
            ->concat($this->ownerMoney($from, $to))
            ->concat($this->entries($from, $to));

        return $rows
            ->filter(fn (array $row) => round($row['amount'], 2) != 0.0)
            ->when($this->onlyBranchId !== null, fn (Collection $rows) => $rows->filter(fn (array $row) => isset($this->buckets()[$row['bucket']])))
            ->sortBy(fn (array $row) => $row['date'].'|'.str_pad((string) $row['order'], 12, '0', STR_PAD_LEFT))
            ->values();
    }

    /**
     * Balances on a day's close (today if null). For each bucket: the opening
     * entry (if any), the balance, and the last count. With an opening
     * balance, only movements from its date on count; without one, everything.
     *
     * @return Collection<string, array>
     */
    public function balances(?string $asOf = null): Collection
    {
        $asOf ??= self::today();
        $openings = $this->openings();
        $movements = $this->movements(null, $asOf, salesByDay: true)->groupBy('bucket');
        $counts = MoneyEntry::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('kind', MoneyEntry::COUNT)
            ->where('status', '!=', 'cancelled')->orderByDesc('entry_date')->orderByDesc('id')->get()
            ->groupBy(fn (MoneyEntry $entry) => $entry->toBucket());

        return collect($this->buckets())->map(function (array $bucket) use ($openings, $movements, $counts) {
            $opening = $openings->get($bucket['key']);
            $rows = collect($movements->get($bucket['key'], []))
                ->when($opening, fn (Collection $rows) => $rows->filter(fn (array $row) => $row['date'] >= $opening->entry_date->toDateString()));

            return $bucket + [
                'opening' => $opening,
                'balance' => round($rows->sum('amount'), 2),
                'in' => round($rows->where('amount', '>', 0)->where('source', '!=', 'entry')->sum('amount'), 2),
                'out' => round(-$rows->where('amount', '<', 0)->where('source', '!=', 'entry')->sum('amount'), 2),
                'last_count' => $counts->get($bucket['key'])?->first(),
            ];
        });
    }

    /** One bucket's balance at the close of a day; what a count is checked against. */
    public function balanceOf(string $bucket, string $asOf): float
    {
        return (float) ($this->balances($asOf)->get($bucket)['balance'] ?? 0.0);
    }

    /** @return Collection<string, MoneyEntry> the active opening entry per bucket */
    public function openings(): Collection
    {
        return MoneyEntry::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('kind', MoneyEntry::OPENING)
            ->where('status', '!=', 'cancelled')->orderBy('id')->get()
            ->keyBy(fn (MoneyEntry $entry) => $entry->toBucket());
    }

    /**
     * Per day, per bucket: money in, money out, net, and by source. Plus the
     * fees and commission earned on counter services that day.
     *
     * @return Collection<string, array{date: string, buckets: Collection, fees: float, unrecorded_in: float, unrecorded_out: float}>
     */
    public function daily(string $from, string $to): Collection
    {
        // Fees are the whole shop's, so a branch on its own isn't shown them.
        $fees = $this->onlyBranchId === null ? $this->feesByDay($from, $to) : [];

        return $this->movements($from, $to)
            ->groupBy('date')
            ->map(function (Collection $rows, string $date) use ($fees) {
                $byBucket = $rows->groupBy('bucket')->map(fn (Collection $bucketRows, string $bucket) => [
                    'bucket' => $bucket,
                    'in' => round($bucketRows->where('amount', '>', 0)->sum('amount'), 2),
                    'out' => round(-$bucketRows->where('amount', '<', 0)->sum('amount'), 2),
                    'net' => round($bucketRows->sum('amount'), 2),
                    'sources' => $bucketRows->groupBy('source')->map(fn (Collection $sourceRows) => [
                        'in' => round($sourceRows->where('amount', '>', 0)->sum('amount'), 2),
                        'out' => round(-$sourceRows->where('amount', '<', 0)->sum('amount'), 2),
                    ]),
                ]);

                return [
                    'date' => $date,
                    'buckets' => $byBucket,
                    'rows' => $rows,
                    'fees' => $fees[$date] ?? 0.0,
                ];
            })
            ->union(collect($fees)->keys()->mapWithKeys(fn (string $date) => [$date => ['date' => $date, 'buckets' => collect(), 'rows' => collect(), 'fees' => $fees[$date]]]))
            ->sortKeysDesc();
    }

    /** Fees and commission (fee − discount) on the counter services that have one, by day. */
    public function feesByDay(string $from, string $to): array
    {
        $fees = [];

        foreach (['wallet_loads', 'bill_payments', 'balance_loads', 'sim_sales', 'nadra_verifications'] as $table) {
            DB::table($table)
                ->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')
                ->whereBetween(DB::raw($this->localDate('created_at')), [$from, $to])
                ->selectRaw($this->localDate('created_at').' as day, SUM(fee) - SUM(discount) as earned')
                ->groupBy('day')
                ->get()
                ->each(function ($row) use (&$fees) {
                    $fees[$row->day] = round(($fees[$row->day] ?? 0.0) + (float) $row->earned, 2);
                });
        }

        return $fees;
    }

    public static function today(): string
    {
        return CarbonImmutable::now(Entitlements::TIMEZONE)->toDateString();
    }

    private function salePayments(?string $from, ?string $to): QueryBuilder
    {
        return $this->source('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sale_payments.shop_id', $this->shopId)
            ->where('sales.status', '!=', 'cancelled')
            // A traded-in phone, store credit or an exchange pays part of a sale without any money moving.
            // A contra sets bills off against what the shop owes the same party: no money either.
            // Cash a courier collected arrives with its payout, net of deductions (courierPayouts()).
            // A gift voucher or deposit was money when it came in (prepaid()).
            // Tax a client withheld went to the tax department, never to the shop.
            // A courier's charges kept out of a shipper's COD were already here with the deposit (codDeposits()).
            ->where(fn ($q) => $q->whereNull('sale_payments.payment_method')->orWhereNotIn('sale_payments.payment_method', [
                'trade_in', 'store_credit', 'loyalty_points', 'exchange', 'contra', 'courier', 'gift_voucher', 'deposit', 'tax_withheld', 'cod',
            ]))
            ->when($from, fn ($q) => $q->where('sale_payments.payment_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('sale_payments.payment_date', '<=', $to));
    }

    /** Added up in the database: a counter that takes a thousand payments a day has far too many to read one by one for a balance. */
    private function salesByDay(?string $to): array
    {
        return $this->salePayments(null, $to)
            // Money in and money out stay apart: a balance shows both.
            ->groupBy('sale_payments.payment_date', 'sale_payments.payment_method', 'sale_payments.shop_account_id', 'sales.branch_id')->groupByRaw('sale_payments.amount < 0')
            ->selectRaw('sale_payments.payment_date, sale_payments.payment_method, sale_payments.shop_account_id, sales.branch_id, SUM(sale_payments.amount) as amount')->get()
            ->map(fn ($row) => $this->row($this->dateOf($row->payment_date), $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id), (float) $row->amount, 'sale', 'Sales', null, 0))->all();
    }

    private function sales(?string $from, ?string $to): array
    {
        return $this->salePayments($from, $to)
            ->get(['sale_payments.id', 'sale_payments.amount', 'sale_payments.payment_date', 'sale_payments.payment_method', 'sale_payments.shop_account_id', 'sales.id as sale_id', 'sales.branch_id'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->payment_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                (float) $row->amount,
                'sale',
                'Sale INV-'.str_pad((string) $row->sale_id, 6, '0', STR_PAD_LEFT),
                ['sales.show', $row->sale_id],
                $row->id,
            ))->all();
    }

    /** A courier's payout (O4): what reached the account, after its charges and tax. Counted with sales. */
    private function courierPayouts(?string $from, ?string $to): array
    {
        return $this->source('courier_settlements')
            ->where('shop_id', $this->shopId)
            ->where('status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('settlement_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('settlement_date', '<=', $to))
            ->get()
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->settlement_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, null),
                (float) $row->net_amount,
                'sale',
                // Food group: the shop's own rider handing cash in is the same settlement, shown as theirs.
                ($row->courier === \App\Enums\CourierKey::OwnRider->value ? 'Rider cash handed in CS-' : 'Courier payout CS-').str_pad((string) $row->id, 6, '0', STR_PAD_LEFT),
                $row->courier === \App\Enums\CourierKey::OwnRider->value ? ['riders.index', null] : ['courier-settlements.show', $row->id],
                $row->id,
            ))->all();
    }

    /** COD reaching a courier's office, in full: a shortage goes back out with its advance (payroll()). */
    private function codDeposits(?string $from, ?string $to): array
    {
        return $this->source('cod_deposits')
            ->leftJoin('courier_riders', 'courier_riders.id', '=', 'cod_deposits.courier_rider_id')
            ->leftJoin('employees', 'employees.id', '=', 'courier_riders.employee_id')
            ->where('cod_deposits.shop_id', $this->shopId)->where('cod_deposits.status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('cod_deposits.deposit_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('cod_deposits.deposit_date', '<=', $to))
            ->get(['cod_deposits.*', 'employees.name as rider_name'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->deposit_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                (float) $row->expected,
                'cod',
                'COD CD-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT).($row->courier !== null ? ' from '.\App\Enums\CourierKey::from($row->courier)->label() : ($row->rider_name ? ' from '.$row->rider_name : ' at the office')),
                ['cod.index', ['tab' => 'deposits']],
                $row->id,
            ))->all();
    }

    /** What a courier paid its shippers: their COD less tax and charges. */
    private function shipperPayouts(?string $from, ?string $to): array
    {
        return $this->source('shipper_payouts')
            ->join('customers', 'customers.id', '=', 'shipper_payouts.customer_id')
            ->where('shipper_payouts.shop_id', $this->shopId)->where('shipper_payouts.status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('shipper_payouts.payout_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('shipper_payouts.payout_date', '<=', $to))
            ->get(['shipper_payouts.*', 'customers.name as customer_name', 'customers.business_name'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->payout_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                -(float) $row->net_amount,
                'cod_payout',
                'COD paid SP-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT).' to '.($row->business_name ?: $row->customer_name),
                ['cod.payout', $row->id],
                $row->id,
            ))->all();
    }

    private function refunds(?string $from, ?string $to): array
    {
        return $this->source('sale_returns')
            ->where('shop_id', $this->shopId)
            ->where('status', '!=', 'cancelled')
            ->where('refund_cash', '!=', 0)
            ->when($from, fn ($q) => $q->where('return_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('return_date', '<=', $to))
            ->get(['id', 'sale_id', 'refund_cash', 'refund_method', 'shop_account_id', 'return_date', 'branch_id'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->return_date),
                $this->bucketFor($row->refund_method, $row->shop_account_id, $row->branch_id),
                -(float) $row->refund_cash,
                'refund',
                'Refund RN-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT).' on INV-'.str_pad((string) $row->sale_id, 6, '0', STR_PAD_LEFT),
                ['sales.show', $row->sale_id],
                $row->id,
            ))->all();
    }

    private function creditCashOuts(?string $from, ?string $to): array
    {
        return $this->source('store_credit_entries')
            ->join('customers', 'customers.id', '=', 'store_credit_entries.customer_id')
            ->where('store_credit_entries.shop_id', $this->shopId)
            ->where('store_credit_entries.type', 'cash_out')
            ->where('store_credit_entries.status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('store_credit_entries.entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('store_credit_entries.entry_date', '<=', $to))
            ->get(['store_credit_entries.*', 'customers.name as customer_name'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->entry_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                (float) $row->amount,
                'credit',
                'Store credit paid out: '.$row->customer_name,
                ['customers.show', $row->customer_id],
                $row->id,
            ))->all();
    }

    /**
     * Money paid ahead (Services group): a deposit when it is received and
     * when any of it is refunded, a gift voucher when it is sold. Using either
     * on a bill later moves no money. A deposit the shop keeps stays in.
     */
    private function prepaid(?string $from, ?string $to): array
    {
        $rows = [];
        $between = fn ($q, string $column) => $q->when($from, fn ($q) => $q->where($column, '>=', $from))->when($to, fn ($q) => $q->where($column, '<=', $to));

        $deposits = $this->source('customer_deposits')->join('customers', 'customers.id', '=', 'customer_deposits.customer_id')
            ->where('customer_deposits.shop_id', $this->shopId)->where('customer_deposits.status', '!=', 'cancelled');

        foreach ($between(clone $deposits, 'customer_deposits.received_on')->get(['customer_deposits.*', 'customers.name as customer_name']) as $row) {
            $rows[] = $this->row($this->dateOf($row->received_on), $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id), (float) $row->amount, 'prepaid',
                'Deposit DP-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT).': '.$row->customer_name, ['customers.show', $row->customer_id], $row->id);
        }

        foreach ($between((clone $deposits)->where('customer_deposits.refunded', '>', 0), 'customer_deposits.refunded_on')->get(['customer_deposits.*', 'customers.name as customer_name']) as $row) {
            $rows[] = $this->row($this->dateOf($row->refunded_on), $this->bucketFor($row->refund_method, $row->refund_account_id, $row->branch_id), -(float) $row->refunded, 'prepaid',
                'Deposit refunded DP-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT).': '.$row->customer_name, ['customers.show', $row->customer_id], $row->id);
        }

        foreach ($between($this->source('gift_vouchers')->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled'), 'sold_on')->get() as $row) {
            $rows[] = $this->row($this->dateOf($row->sold_on), $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id), (float) $row->amount, 'prepaid',
                'Gift voucher '.$row->code.' sold', ['gift-vouchers.index', []], $row->id);
        }

        return $rows;
    }

    private function udhaar(?string $from, ?string $to): array
    {
        return $this->source('udhaar_transactions')
            ->join('customers', 'customers.id', '=', 'udhaar_transactions.customer_id')
            ->where('udhaar_transactions.shop_id', $this->shopId)
            ->where('udhaar_transactions.status', '!=', 'cancelled')
            ->whereNotNull('udhaar_transactions.payment_method')
            ->when($from, fn ($q) => $q->where('udhaar_transactions.transaction_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('udhaar_transactions.transaction_date', '<=', $to))
            ->get(['udhaar_transactions.*', 'customers.name as customer_name'])
            ->map(function ($row) {
                // Given and a reversed repayment send money out; a repayment and a reversed given bring it in.
                $sign = in_array($row->type, ['given', 'repayment_reversal'], true) ? -1 : 1;
                $what = match ($row->type) {
                    'given' => ShopTerm::say('Udhaar given'),
                    'repayment' => ShopTerm::say('Udhaar repaid'),
                    default => ShopTerm::say('Udhaar correction'),
                };

                return $this->row(
                    $this->dateOf($row->transaction_date),
                    $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                    $sign * (float) $row->amount,
                    'udhaar',
                    $what.': '.$row->customer_name,
                    ['udhaar.show', $row->customer_id],
                    $row->id,
                );
            })->all();
    }

    /** Customer payments on counter services: dated rows, plus any older paid amount without one. */
    private function counterPayments(?string $from, ?string $to): array
    {
        $rows = [];

        foreach (self::COUNTER as $key => [$table, $totalColumn, $label, $prefix]) {
            $documents = DB::table($table)->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled');

            $this->source('counter_service_payments')
                ->joinSub($documents->clone()->select(['id', 'branch_id']), 'doc', 'doc.id', '=', 'counter_service_payments.source_id')
                ->where('counter_service_payments.shop_id', $this->shopId)
                ->where('counter_service_payments.source_type', $key)
                ->when($from, fn ($q) => $q->where('counter_service_payments.paid_on', '>=', $from))
                ->when($to, fn ($q) => $q->where('counter_service_payments.paid_on', '<=', $to))
                ->get(['counter_service_payments.*', 'doc.branch_id as doc_branch_id'])
                ->each(function ($payment) use (&$rows, $label, $prefix) {
                    $rows[] = $this->row(
                        $this->dateOf($payment->paid_on),
                        $this->bucketFor($payment->payment_method, $payment->shop_account_id, $payment->doc_branch_id),
                        (float) $payment->amount,
                        'counter',
                        $label.' '.$prefix.str_pad((string) $payment->source_id, 6, '0', STR_PAD_LEFT).' paid',
                        null,
                        $payment->id,
                    );
                });

            // Paid before dated payments were kept (or marked paid in a way that left none): on the record's own day.
            $recorded = DB::table('counter_service_payments')->where('source_type', $key)
                ->selectRaw('source_id, SUM(amount) as paid')->groupBy('source_id');

            $this->windowed($documents->clone(), $table)
                ->leftJoinSub($recorded, 'csp', 'csp.source_id', '=', $table.'.id')
                ->whereRaw('amount_paid - COALESCE(csp.paid, 0) <> 0')
                ->when($from, fn ($q) => $q->where(DB::raw($this->localDate($table.'.created_at')), '>=', $from))
                ->when($to, fn ($q) => $q->where(DB::raw($this->localDate($table.'.created_at')), '<=', $to))
                ->get([$table.'.*', DB::raw('COALESCE(csp.paid, 0) as recorded_paid'), DB::raw($this->localDate($table.'.created_at').' as local_day')])
                ->each(function ($document) use (&$rows, $key, $label, $prefix) {
                    [$method, $account] = $key === 'wallet_load'
                        ? ($document->direction === WalletLoadDirection::CashIn->value ? ['cash', null] : ['account', $document->shop_account_id])
                        : [null, null];

                    $rows[] = $this->row(
                        $document->local_day,
                        $this->bucketFor($method, $account, $document->branch_id),
                        (float) $document->amount_paid - (float) $document->recorded_paid,
                        'counter',
                        $label.' '.$prefix.str_pad((string) $document->id, 6, '0', STR_PAD_LEFT).' paid',
                        null,
                        $document->id,
                    );
                });
        }

        return $rows;
    }

    /** What the shop itself sends on a Wallet Load: from its account (Cash In) or out of cash (Cash Out). */
    private function walletPrincipal(?string $from, ?string $to): array
    {
        return $this->byCreatedDay($this->source('wallet_loads')->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled'), 'wallet_loads', $from, $to)
            ->map(function ($load) {
                $cashIn = $load->direction === WalletLoadDirection::CashIn->value;

                return $this->row(
                    $load->local_day,
                    $cashIn ? $this->bucketFor('account', $load->shop_account_id, $load->branch_id) : $this->bucketFor('cash', null, $load->branch_id),
                    -(float) $load->net_amount,
                    'wallet',
                    ($cashIn ? 'Wallet Cash In WL-' : 'Wallet Cash Out WL-').str_pad((string) $load->id, 6, '0', STR_PAD_LEFT).($cashIn ? ' sent' : ' cash handed over'),
                    null,
                    $load->id,
                );
            })->all();
    }

    private function billPrincipal(?string $from, ?string $to): array
    {
        return $this->byCreatedDay($this->source('bill_payments')->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')->whereNotNull('shop_account_id'), 'bill_payments', $from, $to)
            ->map(fn ($bill) => $this->row(
                $bill->local_day,
                $this->bucketFor('account', $bill->shop_account_id, $bill->branch_id),
                -(float) $bill->amount,
                'bill',
                'Bill BP-'.str_pad((string) $bill->id, 6, '0', STR_PAD_LEFT).' paid from account',
                null,
                $bill->id,
            ))->all();
    }

    private function vendorPayments(?string $from, ?string $to): array
    {
        return $this->source('stock_in_payments')
            ->join('stock_ins', 'stock_ins.id', '=', 'stock_in_payments.stock_in_id')
            ->leftJoin('vendors', 'vendors.id', '=', 'stock_ins.vendor_id')
            ->where('stock_in_payments.shop_id', $this->shopId)
            ->where('stock_ins.status', '!=', 'cancelled')
            // The other half of a trade-in: the phone came in as payment, not for money.
            // So is a vendor credit (debit note, claim) or a contra taken off what's owed.
            ->where(fn ($q) => $q->whereNull('stock_in_payments.payment_method')->orWhereNotIn('stock_in_payments.payment_method', ['trade_in', 'vendor_credit', 'contra']))
            ->when($from, fn ($q) => $q->where('stock_in_payments.payment_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('stock_in_payments.payment_date', '<=', $to))
            ->get(['stock_in_payments.*', 'stock_ins.branch_id', 'vendors.name as vendor_name'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->payment_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                -(float) $row->amount,
                'vendor',
                'Paid '.($row->vendor_name ?? 'for stock'),
                null,
                $row->id,
            ))->all();
    }

    /** A vendor paying back credit they owe the shop (a debit note, a scheme claim). */
    private function vendorRefunds(?string $from, ?string $to): array
    {
        return $this->source('vendor_credit_refunds')
            ->join('vendor_credits', 'vendor_credits.id', '=', 'vendor_credit_refunds.vendor_credit_id')
            ->join('vendors', 'vendors.id', '=', 'vendor_credits.vendor_id')
            ->where('vendor_credit_refunds.shop_id', $this->shopId)
            ->when($from, fn ($q) => $q->where('vendor_credit_refunds.refund_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('vendor_credit_refunds.refund_date', '<=', $to))
            ->get(['vendor_credit_refunds.*', 'vendors.name as vendor_name'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->refund_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, null),
                (float) $row->amount,
                'vendor_refund',
                'Money back from '.$row->vendor_name,
                null,
                $row->id,
            ))->all();
    }

    /** Duty, clearing, freight paid to land an import (Company group P2). */
    private function landedCharges(?string $from, ?string $to): array
    {
        return $this->source('landed_charges')
            ->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')
            ->when($from, fn ($q) => $q->where('paid_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('paid_on', '<=', $to))
            ->get()
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->paid_on),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                -(float) $row->amount,
                'landed',
                'Import charge: '.\App\Enums\LandedChargeKind::from($row->kind)->label().($row->label ? ' ('.$row->label.')' : ''),
                null,
                $row->id,
            ))->all();
    }

    /**
     * A foreign payment's rupees over or under the booked part (Company group
     * P2): stored as rupees moved less rupees booked, so a client's payment
     * adds it and a payment to a vendor takes it away.
     */
    private function exchangeDifferences(?string $from, ?string $to): array
    {
        return $this->source('exchange_differences')
            ->where('shop_id', $this->shopId)
            ->when($from, fn ($q) => $q->where('moved_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('moved_on', '<=', $to))
            ->get()
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->moved_on),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                $row->sale_payment_id !== null ? (float) $row->amount : -(float) $row->amount,
                'fx',
                'Exchange difference: '.$row->currency.' '.number_format((float) $row->foreign_amount, 2).' at '.rtrim(rtrim(number_format((float) $row->paid_rate, 4, '.', ''), '0'), '.'),
                null,
                $row->id,
            ))->all();
    }

    private function expenses(?string $from, ?string $to): array
    {
        return $this->source('expenses')
            ->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')
            // Parts used on a machine (maintenance_job_id) were paid for when bought: no cash moves.
            ->whereNull('payslip_id')->whereNull('employee_advance_id')->whereNull('maintenance_job_id')
            ->when($from, fn ($q) => $q->where('expense_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('expense_date', '<=', $to))
            ->get()
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->expense_date),
                $this->bucketFor($row->payment_method, $row->shop_account_id, $row->branch_id),
                -(float) $row->amount,
                'expense',
                'Expense: '.$row->description,
                ['expenses.index', null],
                $row->id,
            ))->all();
    }

    /** Net pay leaves cash or the chosen account; advances go out and come back. Cash is assumed when no account was picked, as Payroll does. */
    private function payroll(?string $from, ?string $to): array
    {
        $rows = $this->source('payslips')
            ->where('shop_id', $this->shopId)->where('status', 'paid')
            ->when($from, fn ($q) => $q->where('paid_on', '>=', $from))
            ->when($to, fn ($q) => $q->where('paid_on', '<=', $to))
            ->get()
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->paid_on),
                $this->bucketFor($row->shop_account_id ? 'account' : 'cash', $row->shop_account_id, $row->branch_id),
                -(float) $row->net_pay,
                'payroll',
                'Salary: '.$row->employee_name,
                null,
                $row->id,
            ))->all();

        $advances = $this->source('employee_advances')
            ->join('employees', 'employees.id', '=', 'employee_advances.employee_id')
            ->where('employee_advances.shop_id', $this->shopId)->where('employee_advances.status', '!=', 'cancelled')
            ->whereIn('employee_advances.type', ['given', 'repaid'])
            ->when($from, fn ($q) => $q->where('employee_advances.transaction_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('employee_advances.transaction_date', '<=', $to))
            ->get(['employee_advances.*', 'employees.name as employee_name', 'employees.branch_id as employee_branch_id'])
            ->map(fn ($row) => $this->row(
                $this->dateOf($row->transaction_date),
                $this->bucketFor($row->shop_account_id ? 'account' : 'cash', $row->shop_account_id, $row->employee_branch_id),
                ($row->type === 'given' ? -1 : 1) * (float) $row->amount,
                'payroll',
                ($row->type === 'given' ? 'Advance to ' : 'Advance repaid by ').$row->employee_name,
                null,
                $row->id,
            ))->all();

        return array_merge($rows, $advances);
    }

    private function ownerMoney(?string $from, ?string $to): array
    {
        $rows = [];

        foreach (['owner_withdrawals' => 'Owner took out', 'withholding_payments' => 'Withheld salary paid over'] as $table => $label) {
            $this->source($table)
                ->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')
                ->when($from, fn ($q) => $q->where('paid_on', '>=', $from))
                ->when($to, fn ($q) => $q->where('paid_on', '<=', $to))
                ->get()
                ->each(function ($row) use (&$rows, $label) {
                    $rows[] = $this->row(
                        $this->dateOf($row->paid_on),
                        $this->bucketFor($row->payment_method, $row->shop_account_id, null),
                        -(float) $row->amount,
                        'owner',
                        (($row->kind ?? null) === 'cod' ? 'Tax withheld from shippers paid over' : $label).($row->note ? ': '.$row->note : ''),
                        null,
                        $row->id,
                    );
                });
        }

        return $rows;
    }

    private function entries(?string $from, ?string $to): array
    {
        $rows = [];

        MoneyEntry::withoutGlobalScopes()->where('shop_id', $this->shopId)->where('status', '!=', 'cancelled')
            ->when($this->window, fn ($q) => $q->where('user_id', $this->window[0])->whereBetween('created_at', [$this->window[1], $this->window[2]]))
            ->when($from, fn ($q) => $q->where('entry_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('entry_date', '<=', $to))
            ->get()
            ->each(function (MoneyEntry $entry) use (&$rows) {
                $date = $entry->entry_date->toDateString();
                $note = $entry->note ? ': '.$entry->note : '';

                if ($entry->kind === MoneyEntry::TRANSFER) {
                    $rows[] = $this->row($date, $entry->fromBucket() ?? 'unrecorded', -(float) $entry->amount, 'move', 'Money moved out'.$note, null, $entry->id);
                    $rows[] = $this->row($date, $entry->toBucket() ?? 'unrecorded', (float) $entry->amount, 'move', 'Money moved in'.$note, null, $entry->id);

                    return;
                }

                $rows[] = $this->row(
                    $date,
                    $entry->toBucket() ?? 'unrecorded',
                    (float) $entry->amount,
                    'entry',
                    match ($entry->kind) {
                        MoneyEntry::OPENING => 'Opening balance',
                        MoneyEntry::SHIFT => 'Shift count difference',
                        default => 'Count correction',
                    }.$note,
                    null,
                    // Openings sort first on their day, counts last.
                    $entry->kind === MoneyEntry::OPENING ? 0 : PHP_INT_MAX - $entry->id,
                );
            });

        return $rows;
    }

    /** A source table, narrowed to the shift's cashier and hours when there is one. */
    private function source(string $table): QueryBuilder
    {
        return $this->windowed(DB::table($table), $table);
    }

    private function windowed(QueryBuilder $query, string $table): QueryBuilder
    {
        if ($this->window === null) {
            return $query;
        }

        if (in_array($table, self::NOT_BY_USER, true)) {
            return $query->whereRaw('1 = 0');
        }

        [$userId, $from, $to] = $this->window;

        return $query->where($table.'.user_id', $userId)->whereBetween($table.'.created_at', [$from, $to]);
    }

    private function byCreatedDay($query, string $table, ?string $from, ?string $to): Collection
    {
        return $query
            ->when($from, fn ($q) => $q->where(DB::raw($this->localDate($table.'.created_at')), '>=', $from))
            ->when($to, fn ($q) => $q->where(DB::raw($this->localDate($table.'.created_at')), '<=', $to))
            ->get([$table.'.*', DB::raw($this->localDate($table.'.created_at').' as local_day')]);
    }

    /** created_at is stored in UTC; the shop's day is Pakistan time. */
    private function localDate(string $column): string
    {
        $offset = CarbonImmutable::now(Entitlements::TIMEZONE)->utcOffset();

        return "DATE(DATE_ADD({$column}, INTERVAL {$offset} MINUTE))";
    }

    /** A branch's cash sent to head office (CodRemittances): between the two days it is in no bucket. */
    private function codRemittances(?string $from, ?string $to): array
    {
        $rows = [];
        $within = fn (string $date) => ($from === null || $date >= $from) && ($to === null || $date <= $to);
        $remittances = $this->source('cod_remittances')->join('branches', 'branches.id', '=', 'cod_remittances.branch_id')
            ->where('cod_remittances.shop_id', $this->shopId)->where('cod_remittances.status', '!=', RemittanceStatus::Cancelled->value)
            ->when($from, fn ($q) => $q->where(fn ($q) => $q->where('sent_on', '>=', $from)->orWhere('received_on', '>=', $from)))
            ->when($to, fn ($q) => $q->where('sent_on', '<=', $to))
            ->get(['cod_remittances.*', 'branches.name as branch_name']);

        foreach ($remittances as $row) {
            $received = $row->status === RemittanceStatus::Received->value;
            // Counted short, the rest is still the branch's to explain.
            $amount = $received ? (float) $row->received_amount : (float) $row->cod_amount + (float) $row->other_amount;
            $number = CodRemittance::numberOf($row->id);
            $link = ['cod.index', ['tab' => 'branches']];

            if ($within($this->dateOf($row->sent_on))) {
                $rows[] = $this->row($this->dateOf($row->sent_on), $this->bucketFor('cash', null, $row->branch_id), -$amount, 'move', 'Cash to head office '.$number, $link, $row->id);
            }

            if ($received && $within($this->dateOf($row->received_on))) {
                $rows[] = $this->row($this->dateOf($row->received_on), $this->bucketFor($row->payment_method, $row->shop_account_id, null), $amount, 'move', 'Cash from '.$row->branch_name.' '.$number, $link, $row->id);
            }
        }

        return $rows;
    }

    private function dateOf($value): string
    {
        return substr((string) $value, 0, 10);
    }

    private function bucketFor(?string $method, ?int $shopAccountId, ?int $branchId): string
    {
        return MoneyEntry::bucketKey($method, $shopAccountId, $branchId ?? $this->mainBranchId()) ?? 'unrecorded';
    }

    private function mainBranchId(): int
    {
        return $this->mainBranchId ??= BranchContext::current()->mainBranchIdFor($this->shopId);
    }

    private function row(string $date, string $bucket, float $amount, string $source, string $label, ?array $link, int $order): array
    {
        return ['date' => $date, 'bucket' => $bucket, 'amount' => round($amount, 2), 'source' => $source, 'label' => $label, 'link' => $link, 'order' => $order];
    }
}
