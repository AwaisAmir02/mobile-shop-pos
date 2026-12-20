<?php

namespace App\Enums;

use App\Models\Shop;
use App\Support\TypeProfile;
use Illuminate\Support\Facades\Auth;

/**
 * A word on the menu, a page heading or a report that some trades say
 * differently: a school's customers are families, a company's udhaar is its
 * receivables. The word each type uses is in App\Support\TypeProfile; a type
 * that doesn't name one gets default().
 */
enum ShopTerm: string
{
    case Sales = 'sales';
    case Customers = 'customers';
    case Customer = 'customer';
    case Udhaar = 'udhaar';
    case Products = 'products';
    case Vendors = 'vendors';
    case Vendor = 'vendor';
    case Appointments = 'appointments';
    case ServiceMenu = 'service_menu';
    case ImportShipments = 'import_shipments';
    /** The menu section over a school's own screens. */
    case SchoolSection = 'school_section';
    case EnquiriesHint = 'enquiries_hint';

    public function default(): string
    {
        return match ($this) {
            self::Sales => 'Sales',
            self::Customers => 'Customers',
            self::Customer => 'Customer',
            self::Udhaar => 'Udhaar',
            self::Products => 'Products',
            self::Vendors => 'Vendors',
            self::Vendor => 'Vendor',
            self::Appointments => 'Appointments',
            self::ServiceMenu => 'Service Menu',
            self::ImportShipments => 'Import Shipments',
            self::SchoolSection => 'School',
            self::EnquiriesHint => 'Asked, not bought yet',
        };
    }

    public function for(?Shop $shop): string
    {
        return TypeProfile::forShop($shop)->terms[$this->value] ?? $this->default();
    }

    /** The signed-in user's shop's word. */
    public function here(): string
    {
        return $this->for(Auth::user()?->shop);
    }

    /** As it reads mid-sentence: "customer", "family". */
    public function lower(): string
    {
        return mb_strtolower($this->here());
    }

    /**
     * A sentence written for a retail shop, in this shop's words: "Add
     * Customer" reads "Add Family" in a school. Where the trade doesn't say
     * udhaar, the screen takes the trade's own name for it and cash lent to
     * someone is a loan.
     */
    public static function say(string $text, ?Shop $shop = null): string
    {
        $shop ??= Auth::user()?->shop;
        $words = [];

        foreach ([self::Customers, self::Customer, self::Vendors, self::Vendor] as $term) {
            $words[$term->default()] = $term->for($shop);
            $words[mb_strtolower($term->default())] = mb_strtolower($term->for($shop));
        }

        $dues = self::Udhaar->for($shop);

        if ($dues !== self::Udhaar->default()) {
            $words += [
                // The register's unpaid option reads "On credit" in these trades.
                'Partial or Udhaar' => 'Partial or On credit', 'Partial ya Udhaar' => 'Partial ya On credit',
                'Udhaar' => $dues, 'udhaar page' => mb_strtolower($dues).' page', 'udhaar activity' => 'activity',
                'Udhaar Loans' => 'Loans', 'Udhaar loans' => 'Loans', 'Udhaar loan' => 'Loan', 'Udhaar owed' => 'Loans owed', 'Udhaar, sales' => 'Loans, sales',
                'Udhaar Given' => 'Loan Given', 'Udhaar given' => 'Loan given', 'Udhaar paid back' => 'Loan paid back', 'Udhaar repaid' => 'Loan repaid', 'Udhaar correction' => 'Loan correction',
                'udhaar loans' => 'loans', 'udhaar loan' => 'loan', 'udhaar given' => 'a loan given', 'as udhaar' => 'as loans', 'udhaar' => 'loans',
            ];
        }

        return strtr($text, $words);
    }

    /** A column heading or field label that is exactly one of the words ("Customer", "Vendor"): tables, forms and exports all pass through here. */
    public static function heading(?string $text, ?Shop $shop = null): ?string
    {
        return in_array($text, ['Customer', 'Customers', 'Vendor', 'Vendors', 'Udhaar'], true) ? self::say($text, $shop) : $text;
    }

    /** The word behind a permission, so Settings › Roles names a screen as the menu does. */
    public static function forScreen(ShopScreen $screen): ?self
    {
        return match ($screen) {
            ShopScreen::Sales, ShopScreen::SalesEditCancel, ShopScreen::SalesReturns, ShopScreen::SalesViewCostPrice => self::Sales,
            ShopScreen::Customers => self::Customers,
            ShopScreen::Udhaar => self::Udhaar,
            ShopScreen::Products, ShopScreen::StockAdjust => self::Products,
            ShopScreen::Vendors => self::Vendors,
            default => null,
        };
    }
}
