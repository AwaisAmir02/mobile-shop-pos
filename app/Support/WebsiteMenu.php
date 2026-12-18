<?php

namespace App\Support;

use App\Enums\FoodOrderType;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Shop;
use Illuminate\Support\Collection;

/**
 * A food shop's menu as its own website sees it (GET /menu, the public
 * menu.json feed and the hosted order page). Every active item is on it
 * unless the shop hid it from the website; an item finished for today stays,
 * as unavailable. Deals carry their parts and every item its add-on groups,
 * whose option ids an order line sends back as option_ids.
 */
class WebsiteMenu
{
    /** The website's order types, in the order a customer is offered them. */
    public const ORDER_TYPES = [FoodOrderType::Delivery, FoodOrderType::Takeaway];

    /** @return Collection<int, MenuItem> */
    public static function items(int $shopId): Collection
    {
        return MenuItem::withoutGlobalScopes()
            ->with([
                'category' => fn ($query) => $query->withoutGlobalScopes(),
                'modifierGroups' => fn ($query) => $query->withoutGlobalScopes(),
                'modifierGroups.options' => fn ($query) => $query->withoutGlobalScopes(),
                'dealItems' => fn ($query) => $query->withoutGlobalScopes(),
                'dealItems.menuItem' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->where('shop_id', $shopId)
            ->onWebsite()
            ->orderBy('menu_category_id')->orderBy('sort_order')->orderBy('name')
            ->get();
    }

    /** One item a website may order, or null when it isn't on the website's menu. */
    public static function item(int $shopId, int $menuItemId): ?MenuItem
    {
        return MenuItem::withoutGlobalScopes()
            ->with(['modifierGroups' => fn ($query) => $query->withoutGlobalScopes(), 'modifierGroups.options' => fn ($query) => $query->withoutGlobalScopes()])
            ->where('shop_id', $shopId)
            ->onWebsite()
            ->find($menuItemId);
    }

    /** @return list<FoodOrderType> delivery and takeaway, as far as the shop offers them */
    public static function orderTypes(Shop $shop): array
    {
        // No orders from the website while food orders are off its plan.
        if (! $shop->isFood() || ! $shop->usesTool(\App\Enums\FoodTool::Orders)) {
            return [];
        }

        $offered = FoodOrderType::offeredBy($shop);

        return array_values(array_filter(self::ORDER_TYPES, fn (FoodOrderType $type) => in_array($type, $offered, true)));
    }

    /** @return array<string, mixed> the body of GET /menu and menu.json */
    public static function data(Shop $shop): array
    {
        $items = $shop->isFood() && $shop->usesTool(\App\Enums\FoodTool::Menu) ? self::items($shop->id) : collect();
        $categoryIds = $items->pluck('menu_category_id')->filter()->unique();

        $data = [
            'currency' => 'PKR',
            'order_types' => array_map(fn (FoodOrderType $type) => $type->value, self::orderTypes($shop)),
            'categories' => MenuCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('id', $categoryIds)
                ->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (MenuCategory $category) => ['id' => $category->id, 'name' => $category->name, 'sort_order' => $category->sort_order])
                ->values()->all(),
            'items' => $items->map(fn (MenuItem $item) => self::itemData($item))->values()->all(),
        ];

        // Changes whenever anything a website shows changes, so it can tell whether to redraw.
        return ['version' => substr(sha1(json_encode($data)), 0, 16)] + $data;
    }

    /** @return array<string, mixed> */
    public static function itemData(MenuItem $item): array
    {
        return [
            'id' => $item->id,
            'category_id' => $item->menu_category_id,
            'name' => $item->name,
            'price' => self::money($item->price),
            'available' => (bool) $item->is_available,
            'is_deal' => (bool) $item->is_deal,
            'deal_items' => $item->is_deal ? $item->dealItems->map(fn ($part) => ['menu_item_id' => $part->menu_item_id, 'name' => $part->menuItem?->name, 'quantity' => $part->quantity])->values()->all() : [],
            // The shop's own words, never checked by anyone: show it as theirs.
            'allergen_note' => $item->allergen_note,
            'option_groups' => $item->modifierGroups->map(fn ($group) => [
                'id' => $group->id,
                'name' => $group->name,
                'min_choices' => $group->min_choices,
                // 0 means no limit.
                'max_choices' => $group->max_choices,
                'options' => $group->options->map(fn ($option) => ['id' => $option->id, 'name' => $option->name, 'price' => self::money($option->price)])->values()->all(),
            ])->values()->all(),
            'updated_at' => StoreCatalog::time($item->updated_at),
        ];
    }

    public static function money(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
