<?php

namespace App\Fiscal;

use App\Enums\BusinessCategory;
use App\Enums\BusinessGroup;
use App\Enums\FbrActivity;
use App\Enums\FbrSector;
use App\Enums\KpRestaurantType;
use App\Enums\TaxAuthority;
use App\Fiscal\Providers\FbrDigitalInvoicing;
use App\Fiscal\Providers\KpraRims;
use App\Fiscal\Providers\PraIms;
use App\Fiscal\Providers\SrbPos;
use App\Models\Shop;
use App\Models\TaxAuthorityConnection;
use App\Models\User;

/**
 * Which authority a shop reports its bills to, and the rates it would
 * charge, worked out from its business type and province:
 *
 * - Selling goods (retail, wholesale, online, a factory or importer):
 *   sales tax on goods is FBR's, wherever the shop is.
 * - Selling services (food, salons, gyms, repairs, clinics, schools,
 *   couriers, agencies): the province's own authority, PRA in Punjab, SRB
 *   in Sindh, KPRA in Khyber Pakhtunkhwa; FBR for Islamabad.
 *
 * A shop can choose another of the connectable authorities instead
 * (shops.fiscal_authority). The rates are suggestions from
 * config/tax_authorities.php that a shop copies into its own sales tax
 * settings; the till only ever charges the shop's own rates.
 */
final class TaxRules
{
    /**
     * Whether the user manages tax authority connections: the owner of a shop
     * that charges sales tax (a school's fee vouchers never do), or one that
     * is already connected and may want to disconnect.
     */
    public static function offeredTo(User $user): bool
    {
        $shop = $user->shop;

        if (! $user->is_owner || $shop === null || $shop->isEducation()) {
            return false;
        }

        return $shop->sales_tax_enabled || TaxAuthorityConnection::where('shop_id', $shop->id)->exists();
    }

    /** @return list<TaxAuthority> the authorities with a connection built */
    public static function connectable(): array
    {
        return [TaxAuthority::Fbr, TaxAuthority::Pra, TaxAuthority::Srb, TaxAuthority::Kpra];
    }

    public static function provider(TaxAuthority $authority): ?FiscalProvider
    {
        return match ($authority) {
            TaxAuthority::Fbr => app(FbrDigitalInvoicing::class),
            TaxAuthority::Pra => app(PraIms::class),
            TaxAuthority::Srb => app(SrbPos::class),
            TaxAuthority::Kpra => app(KpraRims::class),
            TaxAuthority::Bra => null,
        };
    }

    public static function sellsGoods(Shop $shop): bool
    {
        $group = $shop->business_category?->group();

        return in_array($group, [BusinessGroup::Retail, BusinessGroup::Wholesale, BusinessGroup::Online], true)
            || ($group === BusinessGroup::Company && $shop->business_category !== BusinessCategory::Agency);
    }

    /** What the shop's business type and province point to; null where no province is set for a services business. */
    public static function suggestedAuthority(Shop $shop): ?TaxAuthority
    {
        return self::sellsGoods($shop) ? TaxAuthority::Fbr : $shop->province?->servicesAuthority();
    }

    public static function reportsTo(Shop $shop): ?TaxAuthority
    {
        return $shop->fiscal_authority ?? self::suggestedAuthority($shop);
    }

    /**
     * The suggested cash and card rates for the shop under $authority, and
     * where they come from.
     *
     * @return array{rate: float, card_rate: float, basis: string}|null
     */
    public static function suggestedRates(Shop $shop, TaxAuthority $authority, ?KpRestaurantType $kpType = null): ?array
    {
        $rates = config('tax_authorities.rates.'.$authority->value);
        $food = $shop->isFood();

        [$key, $basis] = match ($authority) {
            TaxAuthority::Fbr => ['goods', 'Standard rate of sales tax on goods. Reduced, exempt and 3rd Schedule goods are set per product.'],
            TaxAuthority::Pra, TaxAuthority::Srb => $food
                ? ['restaurant', 'Restaurant services: the lower rate is for bills paid by card, mobile wallet or QR.']
                : ['services', 'Standard rate on services. Check your service\'s own entry in the Second Schedule.'],
            TaxAuthority::Kpra => $food
                ? [($kpType ?? KpRestaurantType::NonCorporate)->value, 'KP restaurant entry 9801 for '.strtolower(($kpType ?? KpRestaurantType::NonCorporate)->label()).'.']
                : ['services', 'Standard rate on services in Khyber Pakhtunkhwa.'],
            TaxAuthority::Bra => [null, ''],
        };

        if (! is_array($rates) || $key === null || ! isset($rates[$key])) {
            return null;
        }

        return ['rate' => (float) $rates[$key][0], 'card_rate' => (float) $rates[$key][1], 'basis' => $basis];
    }

    public static function defaultActivity(Shop $shop): FbrActivity
    {
        return match ($shop->business_category?->group()) {
            BusinessGroup::Retail, BusinessGroup::Online => FbrActivity::Retailer,
            BusinessGroup::Wholesale => $shop->business_category === BusinessCategory::Distributor ? FbrActivity::Distributor : FbrActivity::Wholesaler,
            BusinessGroup::Company => match ($shop->business_category) {
                BusinessCategory::Manufacturer => FbrActivity::Manufacturer,
                BusinessCategory::TradingCompany => FbrActivity::Importer,
                default => FbrActivity::ServiceProvider,
            },
            default => FbrActivity::ServiceProvider,
        };
    }

    /**
     * The sandbox scenarios PRAL's DI API (v1.12, section 10) lists for a
     * business activity and sector, which the shop passes before PRAL
     * issues its production token.
     *
     * @return list<string>
     */
    public static function fbrScenarios(FbrActivity $activity, FbrSector $sector): array
    {
        $table = config('tax_authorities.fbr_scenarios');
        $extra = $table['sector'][$sector->value] ?? [];

        $list = match (true) {
            $activity === FbrActivity::ServiceProvider => [...$extra, ...$table['services']],
            $activity->sellsToRetail() => [...($sector === FbrSector::AllOther ? $table['base'] : $extra), ...$table['retail']],
            default => [...$table['base'], ...$extra],
        };

        $list = array_values(array_unique($list));
        sort($list);

        return $list;
    }
}
