<?php

namespace App\Enums;

/**
 * The tools a food business uses (Food group P1), the EducationTool pattern:
 * which sub-type gets which is decided in one place,
 * BusinessCategory::foodTools(), and a restaurant that also runs a bakery
 * counter (business_addons) gets both lists. A shop asks with
 * Shop::usesTool(), and a screen behind one is routed with the shop.tool
 * middleware (404 without it).
 *
 * Fast food is a cuisine, not a business type: a restaurant without dine-in
 * (a burger counter, a juice corner, a stall) keeps Tables in its list and
 * switches dine-in off on Food Setup (Shop::servesDineIn()).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them.
 */
enum FoodTool: string
{
    /** Open orders (dine-in, takeaway, delivery), billing with service charge, tax, tips and split bills. */
    case Orders = 'food_orders';
    /** The floor: tables, who sits where, moving an order between tables. */
    case Tables = 'tables';
    /** Kitchen order tickets by station, printed from the browser, and the kitchen display. */
    case Kitchen = 'kitchen';
    /** The menu: items, sizes and add-ons (modifiers), deals and each item's recipe. */
    case Menu = 'menu';
    /** The shop's own riders: delivery bills out with a rider and the cash they bring back. */
    case Riders = 'riders';
    /** Bakery production: finished stock made in-house from its recipe, with its own expiry date. */
    case Production = 'production';
    /** Cake pre-orders: size, flavour, message, pickup date and the deposit taken. */
    case CakeOrders = 'cake_orders';
    /** P2: catering events, quotes per head with options, deposit and the bill on the final headcount. */
    case Catering = 'catering';
    /** P2: table reservations with a clash check, seating them opens their order. */
    case Reservations = 'reservations';
    /** P2: a QR code on each table; guests order from their phone while the table is open. */
    case QrOrdering = 'qr_ordering';
    /** P2: delivery platforms' orders straight into the kitchen (store connections with kitchen on). */
    case Platforms = 'platforms';
    /** Tiffin plans (home kitchen) and standing orders (bakery): the same delivery on set weekdays, billed each week or month. */
    case MealPlans = 'meal_plans';
}
