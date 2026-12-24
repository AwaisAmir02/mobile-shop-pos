<?php

namespace App\Enums;

/**
 * How a meal plan is priced (App\Actions\MealPlanBilling). Per delivery:
 * billed after its period, for the days delivered (skips left out). Fixed:
 * one price a period, billed when the period starts, whatever is skipped.
 */
enum MealPlanPricing: string
{
    case PerDelivery = 'per_delivery';
    case Fixed = 'fixed';

    public function label(): string
    {
        return match ($this) {
            self::PerDelivery => 'For what is delivered',
            self::Fixed => 'A fixed price each period',
        };
    }
}
