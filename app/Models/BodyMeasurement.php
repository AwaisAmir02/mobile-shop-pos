<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One dated set of a member's body measurements (any of them may be left out). */
class BodyMeasurement extends Model
{
    use BelongsToShop;

    /** The measured fields, with their labels and units, in the order they are shown. */
    public const FIELDS = [
        'weight_kg' => ['Weight', 'kg'],
        'body_fat_pct' => ['Body fat', '%'],
        'chest_cm' => ['Chest', 'cm'],
        'waist_cm' => ['Waist', 'cm'],
        'hips_cm' => ['Hips', 'cm'],
        'arm_cm' => ['Arm', 'cm'],
        'thigh_cm' => ['Thigh', 'cm'],
    ];

    protected $fillable = [
        'shop_id', 'customer_id', 'measured_on', 'weight_kg', 'body_fat_pct', 'chest_cm', 'waist_cm',
        'hips_cm', 'arm_cm', 'thigh_cm', 'note', 'user_id',
    ];

    protected function casts(): array
    {
        return array_fill_keys(array_keys(self::FIELDS), 'float') + ['measured_on' => 'date'];
    }
}
