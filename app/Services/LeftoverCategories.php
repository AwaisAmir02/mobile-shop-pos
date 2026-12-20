<?php

namespace App\Services;

use App\Models\AccessoryCategoryOption;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Promotion;
use App\Models\Repair;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;

/**
 * Takes a mobile shop's categories (Mobile Phone, Accessory and the accessory
 * types under it) out of a shop that isn't one, left from before each kind of
 * business had its own (TypeProfile) or from a change of type. Only what was
 * never used or changed goes; anything in use stays and is reported, with why.
 */
class LeftoverCategories
{
    /**
     * @return array{removed: list<string>, kept: array<string, string>} category names; kept ones with the reason
     */
    public function tidy(Shop $shop, bool $dryRun = false): array
    {
        $result = ['removed' => [], 'kept' => []];

        if ($shop->sellsDevices()) {
            return $result;
        }

        return DB::transaction(function () use ($shop, $dryRun, $result) {
            $subs = AccessoryCategoryOption::withoutGlobalScopes()->where('shop_id', $shop->id)->with(['mainCategory' => fn ($q) => $q->withoutGlobalScopes()])->get();
            $goingSubs = [];

            foreach ($subs as $sub) {
                if ($sub->mainCategory?->slug !== 'accessory' || ! in_array($sub->name, AccessoryCategoryOption::DEFAULTS, true)) {
                    continue;
                }

                $reason = $this->subCategoryUse($shop, $sub);

                if ($reason !== null) {
                    $result['kept'][$sub->name] = $reason;

                    continue;
                }

                $goingSubs[] = $sub->id;
                $result['removed'][] = $sub->name;
            }

            $categories = MainCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->whereIn('slug', array_keys(MainCategory::BUILT_IN))->where('is_builtin', true)->get();

            foreach ($categories as $category) {
                $reason = $this->categoryUse($shop, $category)
                    ?? ($subs->where('main_category_id', $category->id)->whereNotIn('id', $goingSubs)->isNotEmpty() ? 'has sub-categories in use or added by the shop' : null);

                if ($reason !== null) {
                    $result['kept'][$category->name] = $reason;

                    continue;
                }

                $result['removed'][] = $category->name;

                if (! $dryRun) {
                    AccessoryCategoryOption::withoutGlobalScopes()->whereIn('id', $goingSubs)->where('main_category_id', $category->id)->delete();
                    $category->delete();
                }
            }

            if (! $dryRun) {
                AccessoryCategoryOption::withoutGlobalScopes()->whereIn('id', $goingSubs)->delete();

                if ($result['removed'] !== []) {
                    // Never left with none: its own starters, as a new shop of its kind gets.
                    MainCategory::ensureDefaultsExist($shop->id);
                }
            }

            return $result;
        });
    }

    private function subCategoryUse(Shop $shop, AccessoryCategoryOption $sub): ?string
    {
        return match (true) {
            $sub->image_path !== null => 'has a picture the shop added',
            Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('details->category', $sub->name)->exists() => 'used by products',
            Repair::withoutGlobalScopes()->where('shop_id', $shop->id)->where('sub_category', $sub->name)->exists() => 'used by repairs',
            default => null,
        };
    }

    private function categoryUse(Shop $shop, MainCategory $category): ?string
    {
        $slug = $category->slug;
        $products = Product::withoutGlobalScopes()->where('shop_id', $shop->id)->where('type', $slug)->count();

        return match (true) {
            $category->name !== MainCategory::BUILT_IN[$slug] => 'renamed by the shop',
            $products > 0 => 'used by '.$products.' '.str('product')->plural($products),
            ProductGroup::withoutGlobalScopes()->where('shop_id', $shop->id)->where('type', $slug)->exists() => 'used by a variant group',
            DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')->where('sales.shop_id', $shop->id)->where('sale_items.product_type', $slug)->exists() => 'in past sales',
            Repair::withoutGlobalScopes()->where('shop_id', $shop->id)->where('category', $slug)->exists() => 'used by repairs',
            Promotion::withoutGlobalScopes()->where('shop_id', $shop->id)->where('applies_to', Promotion::CATEGORIES)->whereJsonContains('targets', $slug)->exists() => 'used by a promotion',
            default => null,
        };
    }
}
