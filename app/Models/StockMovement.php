<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\StockMovementKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One change to a product's stock: written by App\Actions\StockMovements and
 * nowhere else, never edited or deleted. A cancelled document gets a reversing
 * row of its own. One row per batch slice, so stock_in_id names the batch.
 *
 * moved_on is the document's business date, which is what "stock on a date"
 * adds up to; created_at is when it was entered. balance_after is the
 * product's stock right after this row was written, in entry order: with a
 * backdated document it is not the stock on moved_on.
 *
 * branch_id is the branch whose stock moved: the batch's branch for a slice
 * with a batch (Round B: every unit of stock sits in a batch at a branch), else
 * the document's. branch_balance_after is that product's stock at that branch
 * right after the row, counted from the branch's baseline row (kind
 * branch_opening, written when per-branch tracking began) or from zero.
 */
class StockMovement extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'shop_id', 'branch_id', 'product_id', 'stock_in_id', 'quantity', 'balance_after', 'branch_balance_after', 'cost_price',
        'kind', 'source_type', 'source_id', 'source_line_id', 'note', 'user_id', 'moved_on',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => QuantityCast::class,
            'balance_after' => QuantityCast::class,
            'branch_balance_after' => QuantityCast::class,
            'cost_price' => 'decimal:2',
            'kind' => StockMovementKind::class,
            'moved_on' => 'date',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    /** The batch this slice came from or went to. */
    public function stockIn(): BelongsTo
    {
        return $this->belongsTo(StockIn::class)->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The document that moved the stock: a sale, return, stock-in, write-off, production run or product. */
    public function source(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes();
    }
}
