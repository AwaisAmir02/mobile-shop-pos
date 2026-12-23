<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** An operation theatre that bookings are made in. */
class OperationTheatre extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
