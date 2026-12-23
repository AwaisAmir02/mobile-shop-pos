<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A hospital department (Medicine, Surgery, Gynae): its doctors, wards and its own OPD and IPD revenue. */
class Department extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
