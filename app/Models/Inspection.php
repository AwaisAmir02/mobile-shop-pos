<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\InspectionStage;
use App\Enums\InspectionStatus;
use App\Enums\RejectedGoodsStatus;
use App\Enums\RejectReason;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An inspection of goods that arrived or were made (App\Actions\Inspections). */
class Inspection extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'number', 'stage', 'status', 'product_id', 'vendor_id', 'branch_id', 'grn_line_id', 'production_run_id', 'stock_in_id',
        'received_on', 'quantity', 'accepted', 'rejected', 'reject_reason', 'results', 'receipt', 'return_status', 'returned_on', 'return_note',
        'note', 'user_id', 'inspected_by', 'inspected_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'stage' => InspectionStage::class, 'status' => InspectionStatus::class, 'reject_reason' => RejectReason::class,
            'return_status' => RejectedGoodsStatus::class, 'results' => 'array', 'receipt' => 'array',
            'quantity' => QuantityCast::class, 'accepted' => QuantityCast::class, 'rejected' => QuantityCast::class,
            'received_on' => 'date', 'returned_on' => 'date', 'inspected_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withoutGlobalScopes();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function grnLine(): BelongsTo
    {
        return $this->belongsTo(GrnLine::class)->withoutGlobalScopes();
    }

    public function productionRun(): BelongsTo
    {
        return $this->belongsTo(ProductionRun::class)->withoutGlobalScopes();
    }

    public function files(): HasMany
    {
        return $this->hasMany(InspectionFile::class)->orderBy('id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspected_by')->withoutGlobalScopes();
    }

    public function reference(): string
    {
        return 'QC-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isAwaiting(): bool
    {
        return $this->status === InspectionStatus::Awaiting;
    }

    /** Whether any check failed. */
    public function failedChecks(): int
    {
        return count(array_filter($this->results ?? [], fn (array $result) => ! ($result['passed'] ?? false)));
    }
}
