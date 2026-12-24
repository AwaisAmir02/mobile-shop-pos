<?php

namespace App\Models;

use App\Enums\RecipeOwner;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceItem extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'service_category_id',
        'name',
        'price',
        'duration_minutes',
        'capacity',
        'is_active',
        'bookable_online',
        'class_times',
    ];

    protected $attributes = ['capacity' => 1, 'is_active' => true, 'bookable_online' => false];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'duration_minutes' => 'integer', 'capacity' => 'integer', 'is_active' => 'boolean', 'bookable_online' => 'boolean', 'class_times' => 'array'];
    }

    public function serviceCategory(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    /** A class: several people at the same start, up to its capacity. */
    public function isClass(): bool
    {
        return $this->capacity > 1;
    }

    /** @return list<string> the class's start times ("07:00") on an ISO weekday (1 Monday … 7 Sunday) */
    public function classTimesOn(int $weekday): array
    {
        $times = $this->class_times[(string) $weekday] ?? [];

        return collect(is_array($times) ? $times : [])->filter(fn ($t) => is_string($t) && preg_match('/^\d{2}:\d{2}$/', $t))->unique()->sort()->values()->all();
    }

    /** The stock one of it uses up (optional), taken when it is billed (App\Actions\Recipes). */
    public function productsUsed(): HasMany
    {
        return $this->hasMany(RecipeLine::class, 'recipeable_id')->where('recipeable_type', RecipeOwner::ServiceItem->value)->orderBy('id');
    }

    public function servicePayments(): HasMany
    {
        return $this->hasMany(ServicePayment::class);
    }
}
