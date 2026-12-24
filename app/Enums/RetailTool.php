<?php

namespace App\Enums;

/**
 * The Retail group's own counter tools. Which sub-type gets which is decided
 * in one place, BusinessCategory::retailTools(); a shop asks with
 * Shop::usesTool(), and a screen behind one is routed with the shop.tool
 * middleware (404 without it).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them.
 */
enum RetailTool: string
{
    /** A cashier opens a shift with a float and closes it with a count: expected, counted and the difference (App\Actions\CashShifts). */
    case CashShifts = 'cash_shifts';

    /** Customers earn points on what they buy and spend them on a later sale (App\Actions\LoyaltyPoints). */
    case Loyalty = 'loyalty';

    /** Clothing: a garment taken in for altering, with its charge and pickup date, billed when collected (App\Actions\Alterations). */
    case Alterations = 'alterations';

    /** Clothing: items held for a customer against deposits, billed when picked up (App\Actions\Layaways). */
    case Layaway = 'layaway';
}
