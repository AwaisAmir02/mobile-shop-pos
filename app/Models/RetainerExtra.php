<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What staff decided about one month's hours over a retainer's allowance
 * (App\Actions\Retainers): the hours to charge and at what,
 * or 0 hours to let them go. sale_id is the invoice they went on.
 */
class RetainerExtra extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'retainer_id', 'period', 'over_hours', 'hours', 'rate', 'user_id', 'sale_id'];

    protected function casts(): array
    {
        return ['over_hours' => 'decimal:2', 'hours' => 'decimal:2', 'rate' => 'decimal:2'];
    }

    public function retainer(): BelongsTo
    {
        return $this->belongsTo(Retainer::class)->withoutGlobalScopes();
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    /** In the retainer's currency. */
    public function amount(): float
    {
        return round((float) $this->hours * (float) $this->rate, 2);
    }
}
