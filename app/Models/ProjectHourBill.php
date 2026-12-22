<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One invoice made from a project's hours at its hourly rate (App\Actions\ProjectHours). Amounts are in the project's currency. */
class ProjectHourBill extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'project_id', 'sale_id', 'hours', 'rate', 'amount'];

    protected function casts(): array
    {
        return ['hours' => 'decimal:2', 'rate' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }
}
