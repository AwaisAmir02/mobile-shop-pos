<?php

namespace App\Models;

use App\Enums\BusinessCategory;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ShopScope;
use App\Support\TypeProfile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class MainCategory extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'name',
        'slug',
        'is_builtin',
    ];

    protected function casts(): array
    {
        return [
            'is_builtin' => 'boolean',
        ];
    }

    public function subCategories(): HasMany
    {
        return $this->hasMany(AccessoryCategoryOption::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'type', 'slug');
    }

    /** The categories the code knows by slug: 'mobile' asks for a brand and IMEI, 'accessory' for a sub-category. */
    public const BUILT_IN = ['mobile' => 'Mobile Phone', 'accessory' => 'Accessory'];

    /**
     * A shop with no categories gets its kind of business's own (TypeProfile),
     * or "General" when its type names none, so a product always has somewhere
     * to go. Only a mobile shop gets Mobile Phone and Accessory, and gets them
     * even if it has others: it may have been another kind of shop before.
     */
    public static function ensureDefaultsExist(?int $shopId = null): void
    {
        $shopId ??= Auth::user()?->shop_id;

        if (! $shopId) {
            return;
        }

        $slugs = static::withoutGlobalScope(ShopScope::class)->where('shop_id', $shopId)->pluck('slug');
        $type = Shop::whereKey($shopId)->first(['id', 'business_category'])?->business_category;

        if ($type === BusinessCategory::MobileElectronics || ($type === null && $slugs->isEmpty())) {
            foreach (array_diff_key(self::BUILT_IN, $slugs->flip()->all()) as $slug => $name) {
                static::create(['shop_id' => $shopId, 'name' => $name, 'slug' => $slug, 'is_builtin' => true]);
            }

            return;
        }

        if ($slugs->isEmpty() && $type !== null) {
            static::addStarters($shopId, TypeProfile::for($type)->categories ?: ['General']);
        }
    }

    /** Adds the ones the shop doesn't have yet, by name. @param  list<string>  $names */
    public static function addStarters(int $shopId, array $names): void
    {
        foreach ($names as $name) {
            $query = static::withoutGlobalScope(ShopScope::class)->where('shop_id', $shopId);

            if ((clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                continue;
            }

            $base = static::slugFor($name);
            $slug = $base;
            $attempt = 1;

            while ((clone $query)->where('slug', $slug)->exists()) {
                $slug = $base.'-'.(++$attempt);
            }

            static::create(['shop_id' => $shopId, 'name' => $name, 'slug' => $slug, 'is_builtin' => false]);
        }
    }

    /**
     * The category a product form opens on: Mobile Phone for a mobile shop,
     * any other shop's first own category. A left-over built-in one comes last.
     * Blank when there are none.
     */
    public static function defaultSlug(?Shop $shop): string
    {
        $categories = static::query()->orderBy('id')->get(['slug', 'is_builtin']);

        if ($shop?->sellsDevices() && $categories->contains('slug', 'mobile')) {
            return 'mobile';
        }

        return (string) ($categories->sortBy('is_builtin')->first()?->slug ?? '');
    }

    public static function slugFor(string $name): string
    {
        return Str::slug($name);
    }

    /** A built-in category's slug is never given to another: it would ask for an IMEI or a sub-category. */
    public static function uniqueSlugFor(string $name): string
    {
        $base = static::slugFor($name);
        $slug = $base;
        $attempt = 1;

        while (isset(self::BUILT_IN[$slug]) || static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$attempt);
        }

        return $slug;
    }
}
