<?php

namespace App\Actions;

use App\Enums\RecipeOwner;
use App\Models\DealItem;
use App\Models\FoodOrderItem;
use App\Models\KitchenStation;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ModifierGroup;
use App\Support\MenuEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The menu (Food group P1): categories, items with their add-on groups, a
 * deal's parts and each item's recipe. An item's allergen note is saved as
 * the shop typed it: it is their own declaration, never checked or certified
 * by anyone, and every screen and bill shows it as theirs.
 */
class MenuItems
{
    /**
     * @param  array{name: ?string, price: mixed, menu_category_id?: mixed, kitchen_station_id?: mixed, allergen_note?: ?string, is_deal?: bool, is_active?: bool,
     *     modifier_group_ids?: list<mixed>, deal_items?: list<array{menu_item_id: mixed, quantity: mixed}>, recipe?: list<array{product_id: mixed, quantity: mixed}>}  $data
     */
    public static function save(int $shopId, array $data, ?MenuItem $item = null): MenuItem
    {
        $name = trim((string) ($data['name'] ?? ''));
        $price = $data['price'] ?? null;

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the item a name.']);
        }

        if (! is_numeric($price) || (float) $price < 0 || (float) $price > 9999999) {
            throw ValidationException::withMessages(['price' => 'Enter the price in rupees.']);
        }

        $categoryId = self::ownId(MenuCategory::class, $shopId, $data['menu_category_id'] ?? null, 'menuCategoryId', 'Choose one of your menu categories.');
        $stationId = self::ownId(KitchenStation::class, $shopId, $data['kitchen_station_id'] ?? null, 'kitchenStationId', 'Choose one of your kitchen stations.');
        $groupIds = array_values(array_unique(array_map('intval', array_filter($data['modifier_group_ids'] ?? [], 'filled'))));

        if (ModifierGroup::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $groupIds)->count() !== count($groupIds)) {
            throw ValidationException::withMessages(['modifierGroupIds' => 'Choose add-on groups from your own.']);
        }

        $isDeal = (bool) ($data['is_deal'] ?? false);
        $parts = $isDeal ? self::dealParts($shopId, $data['deal_items'] ?? [], $item) : [];

        return DB::transaction(function () use ($shopId, $data, $item, $name, $price, $categoryId, $stationId, $groupIds, $isDeal, $parts) {
            $attributes = [
                'shop_id' => $shopId,
                'name' => mb_substr($name, 0, 120),
                'price' => round((float) $price, 2),
                'menu_category_id' => $categoryId,
                'kitchen_station_id' => $stationId,
                'allergen_note' => filled($data['allergen_note'] ?? null) ? mb_substr(trim((string) $data['allergen_note']), 0, 255) : null,
                'is_deal' => $isDeal,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ];

            $item = $item ? tap($item)->update($attributes) : MenuItem::create($attributes);
            $item->modifierGroups()->sync($groupIds);

            DealItem::withoutGlobalScopes()->where('deal_id', $item->id)->delete();

            foreach ($parts as [$partId, $quantity]) {
                DealItem::create(['shop_id' => $shopId, 'deal_id' => $item->id, 'menu_item_id' => $partId, 'quantity' => $quantity]);
            }

            // A deal takes its parts' recipes; its own recipe is only for anything extra in it.
            Recipes::save($shopId, RecipeOwner::MenuItem, $item->id, $data['recipe'] ?? []);
            MenuEvents::menuChanged($shopId);

            return $item->fresh();
        });
    }

    /** Off for the rest of the day when it runs out, on again when it is back. */
    public static function setAvailable(MenuItem $item, bool $available): void
    {
        if ((bool) $item->is_available === $available) {
            return;
        }

        $item->update(['is_available' => $available]);
        MenuEvents::availabilityChanged($item);
    }

    /** On the shop's own website, or hidden from it (every active item is on it until hidden). */
    public static function setOnWebsite(MenuItem $item, bool $onWebsite): void
    {
        if ((bool) $item->hidden_from_website === ! $onWebsite) {
            return;
        }

        $item->update(['hidden_from_website' => ! $onWebsite]);
        MenuEvents::menuChanged($item->shop_id);
    }

    /** Taken off the menu for good. An item already on orders is kept (hidden) so those orders still read. */
    public static function remove(MenuItem $item): void
    {
        if (FoodOrderItem::withoutGlobalScopes()->where('menu_item_id', $item->id)->exists() || DealItem::withoutGlobalScopes()->where('menu_item_id', $item->id)->exists()) {
            $item->update(['is_active' => false]);
            MenuEvents::menuChanged($item->shop_id);

            return;
        }

        DB::transaction(function () use ($item) {
            Recipes::save($item->shop_id, RecipeOwner::MenuItem, $item->id, []);
            $item->delete();
            MenuEvents::menuChanged($item->shop_id);
        });
    }

    public static function saveCategory(int $shopId, string $name, mixed $stationId, ?MenuCategory $category = null): MenuCategory
    {
        $name = trim($name);

        if ($name === '') {
            throw ValidationException::withMessages(['categoryName' => 'Give the category a name.']);
        }

        if (MenuCategory::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($category, fn ($q) => $q->whereKeyNot($category->id))->exists()) {
            throw ValidationException::withMessages(['categoryName' => 'You already have a category called '.$name.'.']);
        }

        $attributes = ['shop_id' => $shopId, 'name' => mb_substr($name, 0, 60), 'kitchen_station_id' => self::ownId(KitchenStation::class, $shopId, $stationId, 'categoryStationId', 'Choose one of your kitchen stations.')];

        $category = $category ? tap($category)->update($attributes) : MenuCategory::create($attributes);
        MenuEvents::menuChanged($shopId);

        return $category;
    }

    /** @return list<array{0: int, 1: int}> */
    protected static function dealParts(int $shopId, array $rows, ?MenuItem $deal): array
    {
        $parts = [];

        foreach ($rows as $row) {
            if (blank($row['menu_item_id'] ?? null)) {
                continue;
            }

            $part = MenuItem::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_deal', false)->find((int) $row['menu_item_id']);

            if ($part === null || ($deal !== null && $part->id === $deal->id)) {
                throw ValidationException::withMessages(['dealItems' => 'A deal is made of items on your menu (not of other deals).']);
            }

            $quantity = (int) ($row['quantity'] ?? 1);

            if ($quantity < 1 || $quantity > 99) {
                throw ValidationException::withMessages(['dealItems' => 'How many '.$part->name.' are in the deal? 1 to 99.']);
            }

            $parts[] = [$part->id, $quantity];
        }

        if ($parts === []) {
            throw ValidationException::withMessages(['dealItems' => 'Add the items the deal is made of.']);
        }

        return $parts;
    }

    /** @param  class-string<\Illuminate\Database\Eloquent\Model>  $model */
    protected static function ownId(string $model, int $shopId, mixed $id, string $key, string $message): ?int
    {
        if (blank($id)) {
            return null;
        }

        return $model::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey((int) $id)->value('id') ?? throw ValidationException::withMessages([$key => $message]);
    }
}
