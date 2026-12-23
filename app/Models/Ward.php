<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A ward on the bed board (General Male, ICU), with its rooms and their beds. */
class Ward extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'department_id', 'name', 'sort_order'];

    public function rooms(): HasMany
    {
        return $this->hasMany(WardRoom::class)->orderBy('name');
    }
}
