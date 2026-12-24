<?php

namespace App\Models;

use App\Enums\StatutoryDeduction;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Defined by each shop. statutory marks the few the app fills in itself
 * (income tax, EOBI: App\Support\PayrollTax); their lines stay editable.
 * reduces_cost: a fine or unpaid leave lowers what the salary costs the shop.
 * Otherwise it's held for someone else: still a cost, just not take-home pay.
 */
class DeductionType extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'reduces_cost', 'default_amount', 'is_active', 'statutory'];

    protected function casts(): array
    {
        return [
            'reduces_cost' => 'boolean',
            'default_amount' => 'decimal:2',
            'is_active' => 'boolean',
            'statutory' => StatutoryDeduction::class,
        ];
    }
}
