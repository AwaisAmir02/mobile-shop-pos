<?php

namespace App\Actions;

use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\FoodOrderType;
use App\Enums\Province;
use App\Models\DiningTable;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\KitchenStation;
use App\Models\Shop;
use Illuminate\Validation\ValidationException;

/**
 * Food Setup (Food group P1): kitchen stations, tables, and the shop's own
 * bill settings: dine-in on or off, its sales tax rates (cash and card,
 * inclusive or on top), the service charge and the order types it applies
 * to, and tips. The tax settings are the shop's own figures and a label for
 * the bill; nothing is checked against or sent to a tax authority.
 */
class FoodSetup
{
    /** Every food shop starts with one station, so tickets have somewhere to go. */
    public static function createStarters(int $shopId): void
    {
        KitchenStation::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shopId, 'name' => 'Kitchen']);
    }

    /**
     * The sales tax part is any shop's (SalesTaxSettings): a kitchen sets it here, with a cash and a card rate.
     *
     * @param  array{food_dine_in?: bool, sales_tax_enabled?: bool, sales_tax_authority?: ?string, sales_tax_rate?: mixed, sales_tax_card_rate?: mixed,
     *     sales_tax_inclusive?: bool, food_service_charge_percent?: mixed, food_service_charge_types?: list<string>, food_tips_enabled?: bool}  $settings
     */
    public static function saveSettings(Shop $shop, array $settings): Shop
    {
        $tax = SalesTaxSettings::columns([
            'enabled' => $settings['sales_tax_enabled'] ?? false,
            'rate' => $settings['sales_tax_rate'] ?? 0,
            'card_rate' => $settings['sales_tax_card_rate'] ?? 0,
            'inclusive' => $settings['sales_tax_inclusive'] ?? false,
            'authority' => $settings['sales_tax_authority'] ?? null,
        ], ['rate' => 'taxCashRate', 'card_rate' => 'taxCardRate']);

        foreach (['food_service_charge_percent' => 'serviceChargePercent'] as $field => $key) {
            $value = $settings[$field] ?? 0;

            if ($value === '' || $value === null) {
                $value = 0;
            }

            if (! is_numeric($value) || (float) $value < 0 || (float) $value > 50) {
                throw ValidationException::withMessages([$key => 'Enter a percentage from 0 to 50.']);
            }

            $settings[$field] = round((float) $value, 2);
        }

        $types = array_values(array_intersect(array_map('strval', $settings['food_service_charge_types'] ?? []), array_map(fn (FoodOrderType $t) => $t->value, FoodOrderType::cases())));

        if ($settings['food_service_charge_percent'] > 0 && $types === []) {
            throw ValidationException::withMessages(['serviceChargeTypes' => 'Tick the orders the service charge is for (usually dine-in).']);
        }

        $province = $settings['province'] ?? $shop->province?->value;

        if (filled($province) && Province::tryFrom((string) $province) === null) {
            throw ValidationException::withMessages(['province' => 'Choose the province from the list.']);
        }

        $dineIn = (bool) ($settings['food_dine_in'] ?? $shop->food_dine_in);

        if (! $dineIn && $shop->food_dine_in && FoodOrder::withoutGlobalScopes()->where('shop_id', $shop->id)->where('order_type', FoodOrderType::DineIn->value)->where('status', FoodOrderStatus::Open->value)->exists()) {
            throw ValidationException::withMessages(['dineIn' => 'Bill or cancel the open dine-in orders first.']);
        }

        $shop->update($tax + [
            'food_dine_in' => $dineIn,
            'province' => filled($province) ? $province : null,
            'food_service_charge_percent' => $settings['food_service_charge_percent'],
            'food_service_charge_types' => $types === [] ? null : $types,
            'food_tips_enabled' => (bool) ($settings['food_tips_enabled'] ?? true),
        ]);

        // P2: catering's deposit cutoff, reservations and QR ordering, when the screen sends them.
        foreach (['catering_forfeit_days' => [0, 90, 'forfeitDays'], 'reservation_minutes' => [15, 600, 'reservationMinutes'], 'reservation_hold_minutes' => [0, 120, 'holdMinutes']] as $field => [$min, $max, $key]) {
            if (array_key_exists($field, $settings)) {
                $value = (int) $settings[$field];

                if ($value < $min || $value > $max) {
                    throw ValidationException::withMessages([$key => "Enter {$min} to {$max}."]);
                }

                $shop->update([$field => $value]);
            }
        }

        foreach (['reservation_deposits', 'qr_orders_need_approval'] as $field) {
            if (array_key_exists($field, $settings)) {
                $shop->update([$field => (bool) $settings[$field]]);
            }
        }

        return $shop;
    }

    public static function saveStation(int $shopId, string $name, ?KitchenStation $station = null): KitchenStation
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['stationName' => 'Name the station, like Grill or Drinks.']);
        }

        if (KitchenStation::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($station, fn ($q) => $q->whereKeyNot($station->id))->exists()) {
            throw ValidationException::withMessages(['stationName' => 'You already have a station called '.$name.'.']);
        }

        return $station ? tap($station)->update(['name' => mb_substr($name, 0, 40)]) : KitchenStation::create(['shop_id' => $shopId, 'name' => mb_substr($name, 0, 40)]);
    }

    public static function removeStation(KitchenStation $station): void
    {
        if (FoodOrderItem::withoutGlobalScopes()->where('kitchen_station_id', $station->id)->where('status', FoodItemStatus::Sent->value)->exists()) {
            throw ValidationException::withMessages(['station' => $station->name.' has tickets still cooking.']);
        }

        $station->delete();
    }

    public static function saveTable(int $shopId, array $data, ?DiningTable $table = null): DiningTable
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['tableName' => 'Name the table, like T1 or Family 2.']);
        }

        $seats = filled($data['seats'] ?? null) ? (int) $data['seats'] : null;

        if ($seats !== null && ($seats < 1 || $seats > 99)) {
            throw ValidationException::withMessages(['tableSeats' => 'Seats: 1 to 99, or leave it blank.']);
        }

        $attributes = ['shop_id' => $shopId, 'name' => mb_substr($name, 0, 30), 'area' => filled($data['area'] ?? null) ? mb_substr(trim((string) $data['area']), 0, 40) : null, 'seats' => $seats, 'is_active' => (bool) ($data['is_active'] ?? true)];

        return $table ? tap($table)->update($attributes) : DiningTable::create($attributes);
    }

    public static function removeTable(DiningTable $table): void
    {
        if ($table->openOrder() !== null) {
            throw ValidationException::withMessages(['table' => $table->name.' has an open order.']);
        }

        FoodOrder::withoutGlobalScopes()->where('dining_table_id', $table->id)->exists() ? $table->update(['is_active' => false]) : $table->delete();
    }
}
