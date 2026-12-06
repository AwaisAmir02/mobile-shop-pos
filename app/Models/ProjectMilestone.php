<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One milestone of a project: an amount billed as its own invoice (sale_id) when it is reached. */
class ProjectMilestone extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'project_id', 'title', 'amount', 'due_on', 'position', 'sale_id', 'billed_at'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'due_on' => 'date', 'billed_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function isBilled(): bool
    {
        return $this->sale_id !== null;
    }
}
