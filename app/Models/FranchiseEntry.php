<?php

namespace App\Models;

use App\Enums\FranchiseEntryType;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a franchise's running account; never edited, only cancelled. */
class FranchiseEntry extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'franchise_id', 'consignment_id', 'type', 'entry_date', 'base_amount', 'amount', 'note', 'expense_id', 'user_id', 'cancelled_at', 'cancelled_by'];

    protected function casts(): array
    {
        return ['type' => FranchiseEntryType::class, 'entry_date' => 'date', 'base_amount' => 'decimal:2', 'amount' => 'decimal:2', 'cancelled_at' => 'datetime'];
    }

    public function franchise(): BelongsTo
    {
        return $this->belongsTo(Franchise::class)->withoutGlobalScopes();
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class)->withoutGlobalScopes();
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class)->withoutGlobalScopes();
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }
}
