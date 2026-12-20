<?php

namespace App\Enums;

use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * A part of the app that only some kinds of business use. Which type has
 * which, and whether it can switch it on or off, is in App\Support\TypeProfile;
 * Shop::showsModule() answers it for one shop.
 *
 * The values of the six counter modules are the keys Settings › Modules has
 * always used.
 */
enum TypeModule: string
{
    case Sales = 'sales';
    case Stock = 'stock';
    case Promotions = 'promotions';
    case Brands = 'brands';
    case Buybacks = 'buybacks';
    case BalanceLoads = 'balance-loads';
    case WalletLoads = 'wallet-loads';
    case SimSales = 'sim-sales';
    case Bills = 'bills';
    case Nadra = 'nadra';
    case Repairs = 'repairs';

    /** The phone shop's counter, whose fees can carry a commission (Settings › Percentage). */
    public const COMMISSION = [self::SimSales, self::BalanceLoads, self::WalletLoads, self::Bills, self::Nadra];

    /**
     * The permissions that mean nothing without this module, its main screen
     * first. Sales and Products aren't listed: the Sales permission also opens
     * the bills other screens make (a food order's receipt and its refund), and
     * the Products one a salon's Service Menu. Their own screens are closed by
     * the shop.module middleware instead.
     *
     * @return list<ShopScreen>
     */
    public function screens(): array
    {
        return match ($this) {
            self::Sales => [],
            self::Stock => [ShopScreen::StockIns, ShopScreen::StockInsEditCancel, ShopScreen::StockAdjust, ShopScreen::Vendors, ShopScreen::SettingsCategories,
                ShopScreen::PurchaseOrders, ShopScreen::ReceiveGoods, ShopScreen::VendorInvoices, ShopScreen::VendorInvoicesApprove, ShopScreen::StockTransfers],
            self::Promotions => [ShopScreen::Promotions],
            self::Brands => [ShopScreen::SettingsBrands],
            self::Buybacks => [ShopScreen::Buybacks, ShopScreen::BuybacksCancel],
            self::BalanceLoads => [ShopScreen::BalanceLoads, ShopScreen::BalanceLoadsEditCancel],
            self::WalletLoads => [ShopScreen::WalletLoads, ShopScreen::WalletLoadsEditCancel],
            self::SimSales => [ShopScreen::SimSales, ShopScreen::SimSalesEditCancel, ShopScreen::SettingsNetworks],
            self::Bills => [ShopScreen::Bills, ShopScreen::BillsEditCancel, ShopScreen::SettingsBillConfig],
            self::Nadra => [ShopScreen::NadraVerifications, ShopScreen::NadraVerificationsEditCancel],
            self::Repairs => [ShopScreen::Repairs, ShopScreen::RepairsEditCancel],
        };
    }

    /** What shops.hidden_screens holds once the owner has switched it off. @return list<string> */
    public function hiddenKeys(): array
    {
        return match ($this) {
            self::Sales, self::Stock => ['module:'.$this->value],
            default => array_map(fn (ShopScreen $screen) => $screen->value, $this->screens()),
        };
    }

    public static function forScreen(ShopScreen|string $screen): ?self
    {
        static $map = null;

        if ($map === null) {
            $map = [];

            foreach (self::cases() as $module) {
                foreach ($module->screens() as $s) {
                    $map[$s->value] = $module;
                }
            }
        }

        return $map[$screen instanceof ShopScreen ? $screen->value : $screen] ?? null;
    }

    /** The admin and plan switch over the same screens. */
    public function shopModule(): ?ShopModule
    {
        return match ($this) {
            self::Stock => ShopModule::Products,
            self::Promotions => null,
            self::Brands => ShopModule::SettingsBrands,
            self::Nadra => ShopModule::NadraVerifications,
            default => ShopModule::from($this->value),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Sales register',
            self::Stock => 'Products & stock',
            self::Promotions => 'Promotions',
            self::Brands => 'Brands',
            self::Buybacks => 'Used phone buyback',
            self::BalanceLoads => 'Balance loads',
            self::WalletLoads => 'Wallet loads',
            self::SimSales => 'SIM sales',
            self::Bills => 'Bills',
            self::Nadra => 'NADRA verification',
            self::Repairs => 'Repairs',
        };
    }

    /** The line under it in Settings › Modules. */
    public function description(): string
    {
        return match ($this) {
            self::Sales => 'A till for selling items straight from stock, beside Food Orders.',
            self::Stock => 'Sell items as well as your services: products, stock coming in and the suppliers they come from.',
            self::Promotions => 'Time-limited discounts on products.',
            self::Brands => 'Phone brands.',
            self::Buybacks => 'Used phones bought from customers.',
            self::BalanceLoads => 'Mobile load sales and their fees.',
            self::WalletLoads => 'Wallet cash-in and cash-out with fees.',
            self::SimSales => 'SIM sales by network, plus the Networks settings.',
            self::Bills => 'Utility bill collection, plus the Bill providers settings.',
            self::Nadra => 'NADRA verifications and their fees.',
            self::Repairs => 'Device repair job tracking.',
        };
    }

    /** Anything recorded in it: its screens then stay, whatever the shop's type. */
    public function hasRecords(Shop $shop): bool
    {
        return self::recordsFor($shop)[$this->value];
    }

    /**
     * One query for every module, kept for the length of a page request: the
     * menu asks about most of them several times.
     *
     * @return array<string, bool>
     */
    private static function recordsFor(Shop $shop): array
    {
        static $kept = null;
        $kept ??= new \WeakMap;
        $request = request();

        if (! $shop->exists) {
            return array_fill_keys(array_column(self::cases(), 'value'), false);
        }

        if ($request->route() !== null && isset($kept[$request][$shop->id])) {
            return $kept[$request][$shop->id];
        }

        $select = [];
        $bindings = [];

        foreach (self::cases() as $module) {
            $parts = [];

            foreach ($module->recordTables() as $table => $where) {
                $parts[] = "exists(select 1 from {$table} where shop_id = ?{$where})";
                $bindings[] = $shop->id;
            }

            $select[] = '('.implode(' or ', $parts).') as `'.$module->value.'`';
        }

        $found = array_map(fn ($value) => (bool) $value, (array) DB::selectOne('select '.implode(', ', $select), $bindings));

        $byShop = $kept[$request] ?? [];
        $byShop[$shop->id] = $found;
        $kept[$request] = $byShop;

        return $found;
    }

    /** @return array<string, string> table => extra condition */
    private function recordTables(): array
    {
        return match ($this) {
            // The register's own sales: a food order, fee voucher or online order makes a sale too, and has its own screen.
            self::Sales => ['sales' => " and source = '".SaleSource::InStore->value."'"],
            self::Stock => ['products' => '', 'stock_ins' => '', 'vendors' => '', 'purchase_orders' => ''],
            self::Promotions => ['promotions' => ''],
            self::Brands => ['brands' => ''],
            self::Buybacks => ['buybacks' => ''],
            self::BalanceLoads => ['balance_loads' => ''],
            self::WalletLoads => ['wallet_loads' => ''],
            self::SimSales => ['sim_sales' => ''],
            self::Bills => ['bill_payments' => ''],
            self::Nadra => ['nadra_verifications' => ''],
            self::Repairs => ['repairs' => ''],
        };
    }
}
