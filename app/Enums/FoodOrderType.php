<?php

namespace App\Enums;

/** How a food order is served (Food group P1). The service charge applies per type (shops.food_service_charge_types). */
enum FoodOrderType: string
{
    case DineIn = 'dine_in';
    case Takeaway = 'takeaway';
    case Delivery = 'delivery';
    /** P2: a catering event's bill. Never an order on the floor or at the counter (offeredBy leaves it out). */
    case Catering = 'catering';

    public function label(): string
    {
        return match ($this) {
            self::DineIn => 'Dine-in',
            self::Takeaway => 'Takeaway',
            self::Delivery => 'Delivery',
            self::Catering => 'Catering',
        };
    }

    /**
     * The types a shop can take: dine-in only where the shop seats people.
     *
     * @return list<self>
     */
    public static function offeredBy(\App\Models\Shop $shop): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => $type !== self::Catering && ($type !== self::DineIn || $shop->servesDineIn())));
    }

    /**
     * The types a service charge can be set for on Food Setup: catering only for a caterer.
     *
     * @return list<self>
     */
    public static function chargeableBy(\App\Models\Shop $shop): array
    {
        return array_values(array_filter(self::cases(), fn (self $type) => $type !== self::Catering || $shop->usesTool(\App\Enums\FoodTool::Catering)));
    }
}
