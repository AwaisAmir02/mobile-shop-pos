<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** A checklist a shop saved to start job cards from (App\Actions\JobChecklists). */
class ChecklistTemplate extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'items'];

    protected function casts(): array
    {
        return ['items' => 'array'];
    }
}
