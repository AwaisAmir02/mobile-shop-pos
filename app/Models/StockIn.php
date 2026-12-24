<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\PaymentStatus;
use App\Enums\QuantityUnit;
use App\Enums\RecordStatus;
use App\Enums\StockInOrigin;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasCancellation;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StockIn extends Model
{
    use BelongsToShop, BelongsToBranch, HasCancellation;

    protected $fillable = [
        'shop_id',
        'product_id',
        'vendor_id',
        'grn_line_id',
        'product_name',
        'user_id',
        'quantity',
        'unit',
        'pack_name',
        'pack_size',
        'packs',
        'cost_price',
        'selling_price',
        'quantity_remaining',
        'total_cost',
        'payment_status',
        'amount_paid',
        'stock_date',
        'expiry_date',
        'batch_number',
        'free_quantity',
        'note',
        'status',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        // Food group: a bakery's own production, not a purchase (ProductionRuns).
        'production_run_id',
        // A by-product of that run (ProductionRuns::finish), not what it set out to make.
        'is_byproduct',
        // The lines saved together on one Stock In share their first line's id (Purchase Report).
        'receipt_id',
        // Stock found on Adjust stock (WriteOffReason value): no purchase, no vendor, nothing owed.
        'adjustment_reason',
        // Company group P2: bought in a foreign currency (booked in rupees at exchange_rate), and landed charges spread in.
        'currency',
        'exchange_rate',
        'foreign_total',
        'landed_cost',
        // Round B: a branch's opening stock (StockInOrigin), and a batch split off another by a transfer.
        'origin',
        'parent_stock_in_id',
        'stock_transfer_line_id',
    ];

    protected $attributes = ['unit' => 'piece'];

    /**
     * These rows are the FIFO batches selling draws from, so they must never be
     * hidden by branch. Stock-In lists use inCurrentBranch() instead.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'quantity' => QuantityCast::class,
            'unit' => QuantityUnit::class,
            'cost_price' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'is_byproduct' => 'boolean',
            'quantity_remaining' => QuantityCast::class,
            'total_cost' => 'decimal:2',
            'currency' => \App\Enums\Currency::class,
            'exchange_rate' => 'decimal:4',
            'foreign_total' => 'decimal:2',
            'landed_cost' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'amount_paid' => 'decimal:2',
            'stock_date' => 'date',
            'expiry_date' => 'date',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
            'origin' => StockInOrigin::class,
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function grnLine(): BelongsTo
    {
        return $this->belongsTo(GrnLine::class);
    }

    /** The invoice holding this batch, in any state but cancelled. */
    public function activeInvoiceLine(): HasOne
    {
        return $this->hasOne(VendorInvoiceLine::class)->whereNotNull('active_marker');
    }

    /** Set once an approved invoice corrected this batch's cost. */
    public function correctedByInvoice(): HasOne
    {
        return $this->activeInvoiceLine()->where('amended', true);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * Dated history of amount_paid — see StockInPayment. Read-only here:
     * amount_paid itself is still the figure every total uses.
     */
    public function payments(): HasMany
    {
        return $this->hasMany(StockInPayment::class);
    }

    /**
     * Which receipt this line belongs to: the lines one Stock In or goods
     * receipt saved together share their first line's id. A line from before
     * receipts were kept is a receipt of its own.
     */
    public function receiptKey(): int
    {
        return (int) ($this->receipt_id ?? $this->id);
    }

    /** "SR-000123", the receipt's number on the Purchase Report. */
    public function receiptNumber(): string
    {
        return 'SR-'.str_pad((string) $this->receiptKey(), 6, '0', STR_PAD_LEFT);
    }

    public function amountOwed(): float
    {
        if ($this->payment_status === PaymentStatus::Paid) {
            return 0.0;
        }

        return max(0.0, (float) ($this->total_cost ?? 0) - (float) $this->amount_paid);
    }

    /**
     * The one definition of which batch sells next. Off: oldest received
     * first (FIFO). On (FEFO): unexpired with the soonest date, then undated,
     * then expired last, so naive date order can't sell expired stock first.
     * The CASE also settles NULLs, which MySQL would otherwise sort first.
     * Whatever the date order, ties fall back to FIFO.
     */
    public function scopeInSellOrder(Builder $query, bool $byExpiry): void
    {
        // A branch's opening stock sells after every received batch, as stock no batch covered always did.
        $query->orderByRaw('CASE WHEN '.$query->qualifyColumn('origin').' = ? THEN 1 ELSE 0 END', [StockInOrigin::Opening->value]);

        if ($byExpiry) {
            $query->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 WHEN expiry_date < ? THEN 2 ELSE 0 END', [BatchExpiry::today()])
                ->orderBy('expiry_date');
        }

        $query->orderBy('stock_date')->orderBy('id');
    }

    /**
     * The batches $productId sells from next, in sell order. $pool is the branch
     * whose batches these are (Round B: App\Support\BranchStock::pool()), or null
     * for the shop's one pool. Callers always say which. $byExpiry comes from the
     * caller when it has the product; otherwise it's looked up, never assumed.
     */
    public static function availableBatchesFor(int $productId, ?int $pool, ?bool $byExpiry = null)
    {
        $byExpiry ??= (bool) Product::withoutGlobalScopes()->whereKey($productId)->first()?->sellsByExpiry();

        return static::query()
            ->where('product_id', $productId)
            ->when($pool !== null, fn (Builder $query) => $query->where('branch_id', $pool))
            ->where('quantity_remaining', '>', 0)
            ->inSellOrder($byExpiry);
    }

    /** What to call quantity that has left this batch: not all of it was necessarily sold. */
    public function consumedLabel(): string
    {
        if ($this->splitReason() !== null) {
            return 'sold, written off or sent to another branch';
        }

        return StockWriteOffItem::where('stock_in_id', $this->id)
            ->whereHas('writeOff')
            ->exists() ? 'sold or written off' : 'sold';
    }

    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->toDateString() < BatchExpiry::today();
    }

    /** A branch's opening stock (App\Actions\OpeningStock): it follows the product's cost and price. */
    public function isOpening(): bool
    {
        return $this->origin === StockInOrigin::Opening;
    }

    /** Batches a document brought in: every list of stock-ins, purchases and expiry dates. Never a branch's opening stock. */
    public function scopeReceived(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('origin'));
    }

    /**
     * Batches with a cost of their own: received ones, and those a transfer split
     * off one (they carry its cost). Not a branch's opening stock, which follows
     * the product's. What valuation and the ledger's "stock no batch covers" use.
     */
    public function scopeCosted(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->whereNull($query->qualifyColumn('origin'))->orWhereIn($query->qualifyColumn('origin'), StockInOrigin::splitValues()));
    }

    /** A batch split off another branch's by a transfer (StockTransfers::receive). */
    public function isTransferred(): bool
    {
        return $this->origin === StockInOrigin::Transfer;
    }

    /** A batch split off another: by a transfer, or by a return made at another branch (SaleReturns). */
    public function isSplit(): bool
    {
        return in_array($this->origin, [StockInOrigin::Transfer, StockInOrigin::Returned], true);
    }

    /**
     * Why this batch's cost, stock date and expiry are fixed: part of it lives
     * on as another branch's batch with them. Null when nothing was split off.
     */
    public function splitReason(): ?string
    {
        if ($transfer = \App\Actions\StockTransfers::splitting($this)) {
            return 'went to another branch on '.$transfer->reference();
        }

        return static::withoutGlobalScopes()->where('parent_stock_in_id', $this->id)->where('origin', StockInOrigin::Returned->value)->exists()
            ? 'came back on a return at another branch'
            : null;
    }

    /** Branches' opening stock only. */
    public function scopeOpening(Builder $query): void
    {
        $query->where($query->qualifyColumn('origin'), StockInOrigin::Opening->value);
    }

    /**
     * The ids of $productId's opening batches, as a subquery: stock in them is
     * what "stock no batch covers" used to be, so anything that treats that stock
     * apart (ProductStockBuilder, LedgerOpening, Recipes) treats these the same.
     */
    public static function openingIdsFor(int $productId): \Illuminate\Database\Query\Builder
    {
        return static::withoutGlobalScopes()->where('product_id', $productId)->where('origin', StockInOrigin::Opening->value)->select('id')->toBase();
    }
}
