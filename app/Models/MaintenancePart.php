<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A spare part taken from stock for a maintenance job, at cost, with the expense it posted as. */
class MaintenancePart extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'maintenance_job_id', 'branch_id', 'product_id', 'quantity', 'cost', 'used_on', 'expense_id', 'user_id'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'cost' => 'decimal:2', 'used_on' => 'date'];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(MaintenanceJob::class, 'maintenance_job_id')->withoutGlobalScopes();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }
}
