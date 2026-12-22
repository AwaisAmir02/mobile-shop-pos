<?php

namespace App\Ledger;

use App\Models\LedgerAccount;
use App\Models\Shop;
use RuntimeException;

/**
 * The fixed system accounts. A shop can't edit these in v1. Customers, vendors
 * and employees are a party on the line, and branch is a column on the line, so
 * neither multiplies the chart. Sales tax exists only for food businesses (the
 * Food group, 2026-11-28): the tax their own rates put on their bills, held
 * until they pay it over. Nothing here is a tax authority's figure. This chart
 * needs an accountant's review before real shops use it.
 */
class ChartOfAccounts
{
    public const CASH = '1000';
    /** A branch's cash on its way to head office (Courier Network, CodRemittanceBuilder). */
    public const CASH_IN_TRANSIT = '1050';
    public const BANK = '1100';
    public const NOT_CLASSIFIED = '1150';
    public const TAX_DEDUCTED = '1170';
    /** Income tax a client kept back when paying an invoice (Company group, ClientWithholding). */
    public const TAX_DEDUCTED_BY_CUSTOMERS = '1180';
    public const RECEIVABLE = '1200';
    public const EMPLOYEE_ADVANCES = '1250';
    public const INVENTORY = '1300';
    /** Materials issued to a factory's work orders and not yet made into stock (Company group P2, WorkOrderBuilder). */
    public const WORK_IN_PROGRESS = '1310';
    /** Stock sent from one branch and not yet received at the other (Round B, B2; StockTransferBuilder). */
    public const STOCK_IN_TRANSIT = '1320';
    /** A traded-in phone: the sale's Trade-in payment and the buyback's payment meet here and net to zero. */
    public const TRADE_IN = '1350';
    public const EXCHANGE_CLEARING = '1360';
    public const VENDOR_CREDITS = '1370';
    public const CONTRA_CLEARING = '1380';
    public const COURIER_CLEARING = '1390';
    /** COD a courier's riders collected and haven't handed in (Courier group, ConsignmentBuilder). */
    public const COD_TO_HAND_IN = '1395';
    public const CLEARING = '1400';
    public const CANCELLED_UNCONFIRMED = '1450';
    public const PAYABLE = '2000';
    public const WITHHOLDINGS = '2100';
    public const CUSTOMER_CREDIT = '2200';
    public const CUSTOMER_DEPOSITS = '2210';
    public const GIFT_VOUCHERS = '2220';
    /** COD a courier holds for its shippers until it pays them (Courier group, ShipperPayoutBuilder). */
    public const COD_OWED = '2230';
    /** Franchises' shares and corrections, from the day they are earned until they are paid (Courier Network, FranchiseEntryBuilder). */
    public const FRANCHISE_OWED = '2240';
    public const SALES_TAX_PAYABLE = '2300';
    public const TIPS_PAYABLE = '2310';
    public const CAPITAL = '3000';
    public const DRAWINGS = '3100';
    public const OPENING = '3200';
    public const PRIOR_PERIOD = '3300';
    public const SALES = '4000';
    public const SALES_RETURNS = '4050';
    public const DISCOUNTS = '4100';
    /** What customers' loyalty points paid for on their bills (Retail, LoyaltyPoints): given away like a discount. */
    public const LOYALTY_REDEEMED = '4120';
    public const SERVICE_INCOME = '4200';
    public const SERVICE_SALES = '4210';
    public const FEE_INCOME = '4220';
    public const REPAIR_INCOME = '4300';
    public const EXPIRED_CREDIT = '4400';
    public const SCHEME_INCOME = '4450';
    public const DELIVERY_INCOME = '4460';
    public const FORFEITED_DEPOSITS = '4470';
    /** Rupees a foreign-currency payment moved over or under its bill's booked rate (Company group P2): gains credit it, losses debit it. */
    public const EXCHANGE_DIFFERENCE = '4490';
    public const SERVICE_CHARGE_INCOME = '4480';
    public const COGS = '5000';
    public const WRITE_OFFS = '5100';
    public const ADJUSTMENTS = '5200';
    /** A factory's labour and overhead put into the stock it made (Company group, ProductionRunBuilder): a credit against those costs. */
    public const OVERHEAD_ABSORBED = '5250';
    public const SALARIES = '6000';
    public const EXPENSES = '6100';
    public const COURIER_CHARGES = '6150';
    public const FRANCHISE_SHARES = '6160';
    /** Spare parts used on a factory's machines (MaintenanceJobs), out of Inventory at cost: the accountant should confirm. */
    public const REPAIRS_MAINTENANCE = '6170';

    /** @var array<string, array{0: string, 1: string}> code => [name, type] */
    public const ACCOUNTS = [
        self::CASH => ['Cash in Hand', LedgerAccount::ASSET],
        self::CASH_IN_TRANSIT => ['Cash on the Way to Head Office', LedgerAccount::ASSET],
        self::BANK => ['Bank & Wallets', LedgerAccount::ASSET],
        self::NOT_CLASSIFIED => ['Receipts Not Classified', LedgerAccount::ASSET],
        self::TAX_DEDUCTED => ['Tax Deducted by Couriers', LedgerAccount::ASSET],
        self::TAX_DEDUCTED_BY_CUSTOMERS => ['Tax Deducted by Customers', LedgerAccount::ASSET],
        self::RECEIVABLE => ['Accounts Receivable', LedgerAccount::ASSET],
        self::EMPLOYEE_ADVANCES => ['Employee Advances', LedgerAccount::ASSET],
        self::INVENTORY => ['Inventory', LedgerAccount::ASSET],
        self::WORK_IN_PROGRESS => ['Work in Progress', LedgerAccount::ASSET],
        self::STOCK_IN_TRANSIT => ['Stock in Transit', LedgerAccount::ASSET],
        self::TRADE_IN => ['Trade-in Clearing', LedgerAccount::ASSET],
        self::EXCHANGE_CLEARING => ['Exchange Clearing', LedgerAccount::ASSET],
        self::VENDOR_CREDITS => ['Vendor Credits (debit notes & claims)', LedgerAccount::ASSET],
        self::CONTRA_CLEARING => ['Contra Clearing', LedgerAccount::ASSET],
        self::COURIER_CLEARING => ['Courier COD Clearing', LedgerAccount::ASSET],
        self::COD_TO_HAND_IN => ['COD Not Handed In Yet', LedgerAccount::ASSET],
        self::CLEARING => ['Agent Float & Clearing', LedgerAccount::ASSET],
        self::CANCELLED_UNCONFIRMED => ['Cancelled, Cash Unconfirmed', LedgerAccount::ASSET],
        self::PAYABLE => ['Accounts Payable', LedgerAccount::LIABILITY],
        self::WITHHOLDINGS => ['Withholdings Payable', LedgerAccount::LIABILITY],
        self::CUSTOMER_CREDIT => ['Customer Store Credit', LedgerAccount::LIABILITY],
        self::CUSTOMER_DEPOSITS => ['Customer Deposits', LedgerAccount::LIABILITY],
        self::GIFT_VOUCHERS => ['Gift Vouchers Outstanding', LedgerAccount::LIABILITY],
        self::COD_OWED => ['COD Owed to Shippers', LedgerAccount::LIABILITY],
        self::FRANCHISE_OWED => ['Franchise Shares Owed', LedgerAccount::LIABILITY],
        self::SALES_TAX_PAYABLE => ['Sales Tax Collected on Bills', LedgerAccount::LIABILITY],
        self::TIPS_PAYABLE => ['Tips Owed to Staff', LedgerAccount::LIABILITY],
        self::CAPITAL => ["Owner's Capital", LedgerAccount::EQUITY],
        self::DRAWINGS => ["Owner's Drawings", LedgerAccount::EQUITY],
        self::OPENING => ['Opening Balances', LedgerAccount::EQUITY],
        self::PRIOR_PERIOD => ['Prior Period Adjustments', LedgerAccount::EQUITY],
        self::SALES => ['Sales', LedgerAccount::INCOME],
        self::SALES_RETURNS => ['Sales Returns', LedgerAccount::INCOME],
        self::DISCOUNTS => ['Discounts Given', LedgerAccount::INCOME],
        self::LOYALTY_REDEEMED => ['Loyalty Points Redeemed', LedgerAccount::INCOME],
        self::SERVICE_INCOME => ['Service & Commission Income', LedgerAccount::INCOME],
        self::SERVICE_SALES => ['Service & Membership Sales', LedgerAccount::INCOME],
        self::FEE_INCOME => ['Tuition & Fee Income', LedgerAccount::INCOME],
        self::REPAIR_INCOME => ['Repair Income', LedgerAccount::INCOME],
        self::EXPIRED_CREDIT => ['Expired Store Credit', LedgerAccount::INCOME],
        self::SCHEME_INCOME => ['Scheme Claims Received', LedgerAccount::INCOME],
        self::DELIVERY_INCOME => ['Delivery Charges Income', LedgerAccount::INCOME],
        self::FORFEITED_DEPOSITS => ['Forfeited Deposits', LedgerAccount::INCOME],
        self::EXCHANGE_DIFFERENCE => ['Exchange Gain/Loss', LedgerAccount::INCOME],
        self::SERVICE_CHARGE_INCOME => ['Service Charge Income', LedgerAccount::INCOME],
        self::COGS => ['Cost of Goods Sold', LedgerAccount::EXPENSE],
        self::WRITE_OFFS => ['Inventory Write-offs', LedgerAccount::EXPENSE],
        self::ADJUSTMENTS => ['Inventory Adjustments', LedgerAccount::EXPENSE],
        self::OVERHEAD_ABSORBED => ['Production Overhead Absorbed', LedgerAccount::EXPENSE],
        self::SALARIES => ['Salaries & Wages', LedgerAccount::EXPENSE],
        self::EXPENSES => ['General Expenses', LedgerAccount::EXPENSE],
        self::COURIER_CHARGES => ['Courier & Delivery Charges', LedgerAccount::EXPENSE],
        self::FRANCHISE_SHARES => ['Franchise Shares', LedgerAccount::EXPENSE],
        self::REPAIRS_MAINTENANCE => ['Repairs & Maintenance', LedgerAccount::EXPENSE],
    ];

    /**
     * Accounts added to the chart after shops had already started their
     * ledger: created the first time one is posted to. Any other missing
     * account is a fault and fails the posting.
     */
    public const ADDED_LATER = [self::TRADE_IN, self::SALES_RETURNS, self::CUSTOMER_CREDIT, self::EXPIRED_CREDIT, self::EXCHANGE_CLEARING, self::VENDOR_CREDITS, self::CONTRA_CLEARING, self::SCHEME_INCOME, ...self::ON_FIRST_USE];

    /**
     * Accounts only some shops ever use: never in a new chart, only created when
     * first posted to (LedgerPoster::bankAccount), so a shop that doesn't use the
     * tool keeps a chart and Trial Balance without them.
     *
     * - Online P1 (delivery charges, courier payouts). Tax Deducted by Couriers is
     *   the withholding a courier takes from a payout, an asset claimed against
     *   income tax; the accountant should confirm its treatment.
     * - Services group (service sales, deposits, gift vouchers, kept deposits).
     * - Education group (fee income from fee vouchers).
     * - Food group (tips held for staff, service charges) and the sales tax on
     *   bills, now any shop's (Company group P1).
     * - Company group (labour and overhead absorbed into what a factory makes;
     *   tax clients withheld, an asset claimed against income tax: the
     *   accountant should confirm both treatments).
     * - Round B (stock in transit between branches, only with stock per branch).
     * - Courier group (COD not handed in yet, COD owed to shippers; the tax withheld from
     *   shippers is in Withholdings Payable with what is held from salaries), and franchises'
     *   shares, a cost and a debt from the day they are earned: the accountant should
     *   confirm that timing against the courier's own charge, which posts when it is billed.
     *
     * A chart created before 2026-11-27 already has the four Online accounts (the
     * check below didn't match then); they stay, at zero, and nothing removes them.
     */
    public const ON_FIRST_USE = [
        self::TAX_DEDUCTED, self::COURIER_CLEARING, self::DELIVERY_INCOME, self::COURIER_CHARGES,
        self::SERVICE_SALES, self::CUSTOMER_DEPOSITS, self::GIFT_VOUCHERS, self::FORFEITED_DEPOSITS,
        self::FEE_INCOME,
        self::SALES_TAX_PAYABLE, self::TIPS_PAYABLE, self::SERVICE_CHARGE_INCOME,
        self::OVERHEAD_ABSORBED, self::TAX_DEDUCTED_BY_CUSTOMERS,
        self::WORK_IN_PROGRESS, self::EXCHANGE_DIFFERENCE,
        self::STOCK_IN_TRANSIT,
        self::COD_TO_HAND_IN, self::COD_OWED, self::CASH_IN_TRANSIT,
        self::FRANCHISE_OWED, self::FRANCHISE_SHARES,
        self::REPAIRS_MAINTENANCE,
        self::LOYALTY_REDEEMED,
    ];

    public static function ensureFor(Shop $shop): void
    {
        foreach (self::ACCOUNTS as $code => [$name, $type]) {
            // PHP stores numeric-string array keys ('1170') as ints, and the codes are strings.
            $code = (string) $code;

            if (in_array($code, self::ON_FIRST_USE, true)) {
                continue;
            }

            LedgerAccount::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shop->id, 'code' => $code], ['name' => $name, 'type' => $type]);
        }
    }

    /** @return array<string, int> code => id, for a shop whose chart exists */
    public static function idsFor(int $shopId): array
    {
        $ids = LedgerAccount::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('id', 'code')->all();

        if ($ids === []) {
            throw new RuntimeException("Shop {$shopId} has no chart of accounts.");
        }

        return $ids;
    }

    public static function isProfitAndLoss(string $code): bool
    {
        $type = self::ACCOUNTS[$code][1] ?? self::ACCOUNTS[self::parentCode($code)][1] ?? LedgerAccount::ASSET;

        return in_array($type, [LedgerAccount::INCOME, LedgerAccount::EXPENSE], true);
    }

    /** Where money moved, as far as it was recorded. */
    public static function paidThrough(mixed $method, ?int $shopAccountId, string $unrecorded = self::NOT_CLASSIFIED): string
    {
        $method = $method instanceof \BackedEnum ? $method->value : $method;

        return match (true) {
            $shopAccountId !== null => self::bankCode($shopAccountId),
            $method === 'cash' => self::CASH,
            $method === 'account' => self::BANK,
            $method === 'trade_in' => self::TRADE_IN,
            $method === 'store_credit' => self::CUSTOMER_CREDIT,
            $method === 'loyalty_points' => self::LOYALTY_REDEEMED,
            $method === 'exchange' => self::EXCHANGE_CLEARING,
            $method === 'vendor_credit' => self::VENDOR_CREDITS,
            $method === 'contra' => self::CONTRA_CLEARING,
            $method === 'courier' => self::COURIER_CLEARING,
            $method === 'gift_voucher' => self::GIFT_VOUCHERS,
            $method === 'deposit' => self::CUSTOMER_DEPOSITS,
            $method === 'tax_withheld' => self::TAX_DEDUCTED_BY_CUSTOMERS,
            $method === 'cod' => self::COD_OWED,
            default => $unrecorded,
        };
    }

    public static function bankCode(int $shopAccountId): string
    {
        return self::BANK.'-'.$shopAccountId;
    }

    /** A bank sub-account is "1100-7": ShopAccount 7 under Bank & Wallets. */
    public static function parentCode(string $code): string
    {
        return explode('-', $code)[0];
    }
}
