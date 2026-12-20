<?php

namespace Tests\Feature;

use App\Models\AccessoryCategoryOption;
use App\Models\MainCategory;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\LeftoverCategories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Mobile Phone, Accessory and their sub-categories leave the shops that never used them, and only those (shops:tidy-categories). */
class LeftoverCategoriesTest extends TestCase
{
    use RefreshDatabase;

    /** A shop as it was before each type had its own categories. */
    private function oldShop(?string $type): Shop
    {
        $shop = Shop::create(['name' => 'Old '.$type, 'business_category' => $type]);
        $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));

        MainCategory::create(['shop_id' => $shop->id, 'name' => 'Mobile Phone', 'slug' => 'mobile', 'is_builtin' => true]);
        $accessory = MainCategory::create(['shop_id' => $shop->id, 'name' => 'Accessory', 'slug' => 'accessory', 'is_builtin' => true]);

        foreach (AccessoryCategoryOption::DEFAULTS as $name) {
            AccessoryCategoryOption::create(['shop_id' => $shop->id, 'main_category_id' => $accessory->id, 'name' => $name]);
        }

        return $shop;
    }

    /** @return list<string> */
    private function names(Shop $shop): array
    {
        return MainCategory::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('id')->pluck('name')->all();
    }

    public function test_unused_ones_go_and_the_shop_gets_its_own_starters(): void
    {
        $salon = $this->oldShop('salon');
        $result = app(LeftoverCategories::class)->tidy($salon);

        $this->assertSame([], $result['kept']);
        $this->assertCount(9, $result['removed']);
        $this->assertSame(['Retail products'], $this->names($salon));
        $this->assertSame(0, AccessoryCategoryOption::withoutGlobalScopes()->count());
    }

    public function test_a_category_with_a_product_stays_with_the_reason(): void
    {
        $other = $this->oldShop('other');
        Product::create(['shop_id' => $other->id, 'type' => 'accessory', 'name' => 'Cover', 'price' => 100, 'stock_quantity' => 1, 'details' => ['category' => 'Case / Cover']]);

        $result = app(LeftoverCategories::class)->tidy($other);

        $this->assertSame(['Case / Cover' => 'used by products', 'Accessory' => 'used by 1 product'], $result['kept']);
        $this->assertSame(['Accessory'], $this->names($other));
        $this->assertSame(['Case / Cover'], AccessoryCategoryOption::withoutGlobalScopes()->pluck('name')->all());
    }

    public function test_an_archived_product_a_custom_sub_category_and_a_new_name_all_count_as_use(): void
    {
        $archived = $this->oldShop('clothing');
        $product = Product::create(['shop_id' => $archived->id, 'type' => 'mobile', 'name' => 'Phone', 'price' => 100, 'stock_quantity' => 0, 'details' => []]);
        $product->forceFill(['archived_at' => now()])->save();
        $this->assertArrayHasKey('Mobile Phone', app(LeftoverCategories::class)->tidy($archived)['kept']);

        $custom = $this->oldShop('kiryana');
        AccessoryCategoryOption::create(['shop_id' => $custom->id, 'main_category_id' => MainCategory::withoutGlobalScopes()->where('shop_id', $custom->id)->where('slug', 'accessory')->value('id'), 'name' => 'Torches']);
        MainCategory::withoutGlobalScopes()->where('shop_id', $custom->id)->where('slug', 'mobile')->update(['name' => 'Handsets']);
        $kept = app(LeftoverCategories::class)->tidy($custom)['kept'];
        ksort($kept);
        $this->assertSame(['Accessory' => 'has sub-categories in use or added by the shop', 'Handsets' => 'renamed by the shop'], $kept);
    }

    public function test_the_command_only_lists_until_forced_and_never_touches_a_mobile_shop(): void
    {
        $salon = $this->oldShop('salon');
        $mobile = $this->oldShop('mobile_electronics');
        $untyped = $this->oldShop(null);

        $this->artisan('shops:tidy-categories')->expectsOutputToContain('run again with --force')->assertSuccessful();
        $this->assertSame(['Mobile Phone', 'Accessory'], $this->names($salon));

        $this->artisan('shops:tidy-categories --force')->expectsOutputToContain('Removed 9.')->assertSuccessful();
        $this->assertSame(['Retail products'], $this->names($salon));
        $this->assertSame(['Mobile Phone', 'Accessory'], $this->names($mobile));
        $this->assertSame(['Mobile Phone', 'Accessory'], $this->names($untyped));

        $this->artisan('shops:tidy-categories --force')->expectsOutputToContain('Nothing to remove.')->assertSuccessful();
    }
}
