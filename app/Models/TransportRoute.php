<?php

namespace App\Models;

use App\Enums\StudentStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A van or bus route with its monthly fee. A student on it is billed that
 * fee under the school's Transport fee head (FeeVouchers::compose), unless
 * they have an own amount for that head.
 */
class TransportRoute extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'monthly_fee', 'vehicle', 'driver_name', 'driver_phone', 'stops', 'is_active'];

    protected $attributes = ['monthly_fee' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return ['monthly_fee' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function students(): HasMany
    {
        return $this->hasMany(Student::class)->where('status', StudentStatus::Active->value)->orderBy('name');
    }
}
