<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A shop's own kind of leave (Annual, Sick, Casual...): its days a year, blank for no limit, and whether it is paid. */
class LeaveType extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'days_per_year', 'is_paid', 'is_active'];

    protected $attributes = ['is_paid' => true, 'is_active' => true];

    protected function casts(): array
    {
        return ['days_per_year' => 'decimal:1', 'is_paid' => 'boolean', 'is_active' => 'boolean'];
    }
}
