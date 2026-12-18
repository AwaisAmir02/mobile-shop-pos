<?php

namespace App\Services;

use App\Enums\BusinessCategory;
use App\Enums\ShopScreen;
use App\Models\MainCategory;
use App\Models\Scopes\ShopScope;
use App\Models\Shop;

class BusinessCategories
{
    public static function modules(): array
    {
        return [
            'balance-loads' => ['label' => 'Balance loads', 'description' => 'Mobile load sales and their fees.', 'screens' => [ShopScreen::BalanceLoads, ShopScreen::BalanceLoadsEditCancel]],
            'wallet-loads' => ['label' => 'Wallet loads', 'description' => 'Wallet cash-in and cash-out with fees.', 'screens' => [ShopScreen::WalletLoads, ShopScreen::WalletLoadsEditCancel]],
            'sim-sales' => ['label' => 'SIM sales', 'description' => 'SIM sales by network, plus the Networks settings.', 'screens' => [ShopScreen::SimSales, ShopScreen::SimSalesEditCancel, ShopScreen::SettingsNetworks]],
            'bills' => ['label' => 'Bills', 'description' => 'Utility bill collection, plus the Bill providers settings.', 'screens' => [ShopScreen::Bills, ShopScreen::BillsEditCancel, ShopScreen::SettingsBillConfig]],
            'nadra' => ['label' => 'NADRA verification', 'description' => 'NADRA verifications and their fees.', 'screens' => [ShopScreen::NadraVerifications, ShopScreen::NadraVerificationsEditCancel]],
            'repairs' => ['label' => 'Repairs', 'description' => 'Device repair job tracking.', 'screens' => [ShopScreen::Repairs, ShopScreen::RepairsEditCancel]],
        ];
    }

    public static function hiddenModules(Shop $shop): array
    {
        $hidden = $shop->hidden_screens ?? [];

        return array_keys(array_filter(self::modules(), fn (array $module) => in_array($module['screens'][0]->value, $hidden, true)));
    }

    public function setHiddenModules(Shop $shop, array $moduleKeys): void
    {
        $modules = self::modules();
        $moduleKeys = array_values(array_intersect($moduleKeys, array_keys($modules)));

        $screens = collect($moduleKeys)->flatMap(fn (string $key) => array_map(fn (ShopScreen $screen) => $screen->value, $modules[$key]['screens']));

        if (empty(array_diff(['sim-sales', 'balance-loads', 'wallet-loads'], $moduleKeys))) {
            $screens->push(ShopScreen::SettingsPercentage->value);
        }

        $shop->update(['hidden_screens' => $screens->isEmpty() ? null : $screens->unique()->values()->all()]);
    }

    public function applyDefaults(Shop $shop): void
    {
        // Starter records come with the shop, whatever its plan's limits (PlanLimitGuard).
        \App\Support\PlanLimitGuard::withoutChecks(fn () => $this->applyStarterDefaults($shop));
    }

    protected function applyStarterDefaults(Shop $shop): void
    {
        $category = $shop->business_category;

        if ($category === null) {
            return;
        }

        $this->setHiddenModules($shop, $category->showsMobileModules() ? [] : array_keys(self::modules()));
        $this->createStarterCategories($shop, $category);

        if ($category->tracksExpiryByDefault() && ! $shop->expiry_tracking_enabled) {
            $shop->update(['expiry_tracking_enabled' => true]);
        }

        $this->createStarterServiceCategories($shop, $category);

        // A school starts with Tuition, Admission, Annual charges and Exam fee; amounts are the school's to fill in.
        if ($category->group() === \App\Enums\BusinessGroup::Education) {
            \App\Actions\FeeHeads::createStarters($shop->id);
            \App\Actions\GradingScales::createStarter($shop->id);

            if ($category !== \App\Enums\BusinessCategory::Academy) {
                \App\Actions\Subjects::createStarters($shop->id);
            }
        }

        // A kitchen starts with one station, and with weighed quantities on: ingredients go by the kg and litre.
        if ($category->group() === \App\Enums\BusinessGroup::Food) {
            \App\Actions\FoodSetup::createStarters($shop->id);

            if (! $shop->measured_units_enabled) {
                $shop->update(['measured_units_enabled' => true]);
            }
        }

        // A factory or importer buys materials by the kg, litre and metre.
        if (in_array($category, [BusinessCategory::Manufacturer, BusinessCategory::TradingCompany], true) && ! $shop->measured_units_enabled) {
            $shop->update(['measured_units_enabled' => true]);
        }
    }

    /** A service business starts with categories for its service menu (Hair, Skin… or Labour, Site visits). */
    protected function createStarterServiceCategories(Shop $shop, BusinessCategory $category): void
    {
        foreach ($category->starterServiceCategories() as $name) {
            \App\Models\ServiceCategory::withoutGlobalScope(ShopScope::class)->firstOrCreate(['shop_id' => $shop->id, 'name' => $name]);
        }
    }

    protected function createStarterCategories(Shop $shop, BusinessCategory $category): void
    {
        if ($category->starterCategories() === []) {
            return;
        }

        MainCategory::ensureDefaultsExist($shop->id);

        foreach ($category->starterCategories() as $name) {
            $query = MainCategory::withoutGlobalScope(ShopScope::class)->where('shop_id', $shop->id);

            if ((clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                continue;
            }

            $base = MainCategory::slugFor($name);
            $slug = $base;
            $attempt = 1;

            while ((clone $query)->where('slug', $slug)->exists()) {
                $slug = $base.'-'.(++$attempt);
            }

            MainCategory::create(['shop_id' => $shop->id, 'name' => $name, 'slug' => $slug, 'is_builtin' => false]);
        }
    }
}
