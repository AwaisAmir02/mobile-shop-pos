<?php

namespace App\Models;

use App\Enums\RejectReason;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** Part of a run's rejected_quantity, with why (Company group P2). The lines of a run add up to its rejected_quantity. */
class ProductionReject extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'production_run_id', 'reason', 'quantity', 'note'];

    protected function casts(): array
    {
        return ['reason' => RejectReason::class, 'quantity' => 'decimal:3'];
    }
}
