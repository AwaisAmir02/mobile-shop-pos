<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasImage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class AccessoryCategoryOption extends Model
{
    use BelongsToShop, HasImage;

    public const DEFAULTS = [
        'Case / Cover',
        'Charger',
        'Cable',
        'Screen Protector',
        'Earphones',
        'Power Bank',
        'Other',
    ];

    protected $fillable = [
        'shop_id',
        'main_category_id',
        'name',
        'image_path',
    ];

    public function mainCategory(): BelongsTo
    {
        return $this->belongsTo(MainCategory::class);
    }

    /** A mobile shop's accessory types. Every other shop starts with no sub-categories. */
    public static function ensureDefaultsExist(): void
    {
        if (! Auth::user()?->shop?->sellsDevices() || static::query()->exists()) {
            return;
        }

        MainCategory::ensureDefaultsExist();
        $accessory = MainCategory::where('slug', 'accessory')->first();

        if ($accessory === null) {
            return;
        }

        foreach (self::DEFAULTS as $name) {
            static::create(['main_category_id' => $accessory->id, 'name' => $name]);
        }
    }
}
