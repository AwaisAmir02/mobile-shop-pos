<?php

namespace App\Models;

use App\Enums\QualityIssueStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A quality problem: what went wrong, why, what was done and who sees it through. */
class QualityIssue extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'number', 'status', 'inspection_id', 'product_id', 'vendor_id', 'title', 'cause', 'action', 'responsible_id', 'found_on', 'closed_at', 'user_id'];

    protected function casts(): array
    {
        return ['status' => QualityIssueStatus::class, 'found_on' => 'date', 'closed_at' => 'datetime'];
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class)->withoutGlobalScopes();
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id')->withoutGlobalScopes();
    }

    public function reference(): string
    {
        return 'QP-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }
}
