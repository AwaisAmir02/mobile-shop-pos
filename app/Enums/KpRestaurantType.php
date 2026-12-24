<?php

namespace App\Enums;

/**
 * The kinds of food business the Khyber Pakhtunkhwa Sales Tax on Services
 * Act's restaurant entry (9801) taxes at different rates.
 */
enum KpRestaurantType: string
{
    case NonCorporate = 'non_corporate';
    case Corporate = 'corporate';
    case Dhaba = 'dhaba';
    case Caterer = 'caterer';

    public function label(): string
    {
        return match ($this) {
            self::NonCorporate => 'Restaurant or hotel (not a company)',
            self::Corporate => 'Restaurant run by a company',
            self::Dhaba => 'Dhaba or roadside eatery',
            self::Caterer => 'Caterer',
        };
    }
}
