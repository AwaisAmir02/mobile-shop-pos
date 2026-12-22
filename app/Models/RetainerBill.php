<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One month of a retainer that has been billed (period "2026-12"), and its invoice. */
class RetainerBill extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'retainer_id', 'period', 'sale_id', 'included_hours', 'rollover_hours'];

    /** The hour terms are the ones the month was billed on. */
    protected function casts(): array
    {
        return ['included_hours' => 'decimal:2', 'rollover_hours' => 'decimal:2'];
    }

    public function retainer(): BelongsTo
    {
        return $this->belongsTo(Retainer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }
}
