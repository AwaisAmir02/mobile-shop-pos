<?php

namespace App\Models;

use App\Enums\PayerKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** An insurer, TPA, company panel or Sehat Card that pays for some patients: the shop's own list, edited as panels change. */
class HealthPayer extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'kind', 'contact', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['kind' => PayerKind::class, 'is_active' => 'boolean'];
    }
}
