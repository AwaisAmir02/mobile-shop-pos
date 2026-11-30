<?php

namespace App\Models;

use App\Enums\RecipeOwner;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Something on the menu (Food group P1). It is not stock: what it takes from
 * stock is its recipe (recipe_lines), drawn when it is billed
 * (App\Actions\Recipes). A deal is made of other items (deal_items) and takes
 * their recipes. allergen_note is the shop's own words, shown as theirs and
 * never as verified.
 */
class MenuItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'menu_category_id', 'kitchen_station_id', 'name', 'price', 'is_deal', 'allergen_note', 'is_available', 'is_active', 'sort_order', 'hidden_from_website'];

    protected $attributes = ['price' => 0, 'is_deal' => false, 'is_available' => true, 'is_active' => true, 'hidden_from_website' => false];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'is_deal' => 'boolean', 'is_available' => 'boolean', 'is_active' => 'boolean', 'hidden_from_website' => 'boolean'];
    }

    /** On the shop's own website (App\Support\WebsiteMenu): active and not hidden from it. */
    public function scopeOnWebsite(Builder $query): void
    {
        $query->where('menu_items.is_active', true)->where('menu_items.hidden_from_website', false);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MenuCategory::class, 'menu_category_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'kitchen_station_id');
    }

    public function modifierGroups(): BelongsToMany
    {
        return $this->belongsToMany(ModifierGroup::class)->orderBy('modifier_groups.id');
    }

    /** The items a deal is made of. */
    public function dealItems(): HasMany
    {
        return $this->hasMany(DealItem::class, 'deal_id')->orderBy('id');
    }

    public function recipeLines(): HasMany
    {
        return $this->hasMany(RecipeLine::class, 'recipeable_id')->where('recipeable_type', RecipeOwner::MenuItem->value)->orderBy('id');
    }

    /** The station its tickets go to: its own, else its category's. */
    public function stationId(): ?int
    {
        return $this->kitchen_station_id ?? $this->category?->kitchen_station_id;
    }
}
