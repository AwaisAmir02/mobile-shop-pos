<?php

namespace App\Models;

use App\Enums\StockTransferStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\BranchContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * Stock moved from one branch to another (Round B, B2): draft, sent, received,
 * or cancelled before it was received. App\Actions\StockTransfers is the only
 * writer. It belongs to two branches, so it isn't filtered like a one-branch
 * record: lists use scopeTouching() for the branch being looked at.
 */
class StockTransfer extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'number',
        'from_branch_id',
        'to_branch_id',
        'status',
        'note',
        'user_id',
        'sent_on',
        'sent_by',
        'received_on',
        'received_by',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'status' => StockTransferStatus::class,
            'sent_on' => 'date',
            'received_on' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockTransferLine::class)->orderBy('id');
    }

    public function slices(): HasManyThrough
    {
        return $this->hasManyThrough(StockTransferSlice::class, StockTransferLine::class)->orderBy('stock_transfer_slices.id');
    }

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withoutGlobalScopes();
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** Transfers out of or into $branchId; every one when null ("All branches"). */
    public function scopeTouching(Builder $query, ?int $branchId): void
    {
        if ($branchId !== null) {
            $query->where(fn (Builder $q) => $q->where('from_branch_id', $branchId)->orWhere('to_branch_id', $branchId));
        }
    }

    /** Transfers the branch being looked at sent or receives. */
    public function scopeInCurrentBranch(Builder $query): void
    {
        $query->touching(BranchContext::current()->scopeBranchId());
    }

    public function reference(): string
    {
        return 'TR-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isDraft(): bool
    {
        return $this->status === StockTransferStatus::Draft;
    }

    public function isSent(): bool
    {
        return $this->status === StockTransferStatus::Sent;
    }

    public function isReceived(): bool
    {
        return $this->status === StockTransferStatus::Received;
    }

    public function isCancelled(): bool
    {
        return $this->status === StockTransferStatus::Cancelled;
    }

    /** What the stock on it cost, as it left the sending branch. Nothing until sent. */
    public function value(): float
    {
        return round($this->slices->sum(fn (StockTransferSlice $slice) => $slice->value()), 2);
    }

    /** What arrived, at the same cost; the rest was short. */
    public function receivedValue(): float
    {
        return round($this->slices->sum(fn (StockTransferSlice $slice) => $slice->receivedValue()), 2);
    }
}
