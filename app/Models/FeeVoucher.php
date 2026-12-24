<?php

namespace App\Models;

use App\Enums\SaleStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A family's fee voucher for one month (App\Actions\FeeVouchers). The bill
 * itself is the Sale (source fee_voucher, fee lines per child), so what is
 * owed, paid and reminded works as for any bill; this row adds what a school
 * needs around it: the month, the issue and due dates, the voucher it
 * replaced, and when the parent was told.
 *
 * Cancelled with its sale: a voucher whose sale is cancelled reads as
 * cancelled (isCancelled()), and the screens list it only on request.
 */
class FeeVoucher extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'branch_id', 'sale_id', 'challan_no', 'customer_id', 'period', 'semester_id',
        'issued_on', 'due_on', 'replaces_voucher_id', 'notified_at', 'due_reminded_at', 'fined_at', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'period' => 'date',
            'issued_on' => 'date',
            'due_on' => 'date',
            'notified_at' => 'datetime',
            'due_reminded_at' => 'datetime',
            'fined_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScope(ExcludesCancelledSalesScope::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /** The semester it bills, for a college class in semesters; null for a monthly voucher. */
    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_voucher_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class, 'sale_id', 'sale_id')->orderBy('id');
    }

    public function number(): string
    {
        return 'FV-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    /** "November 2026", or the semester's name ("Fall 2026"). */
    public function periodLabel(): string
    {
        if ($this->semester_id !== null) {
            return $this->semester?->name ?? $this->period->format('F Y');
        }

        return $this->period->format('F Y');
    }

    public function isCancelled(): bool
    {
        return $this->sale?->status === SaleStatus::Cancelled;
    }

    public function total(): float
    {
        return round((float) $this->sale?->total, 2);
    }

    public function amountDue(): float
    {
        return $this->isCancelled() ? 0.0 : round(max(0.0, (float) $this->sale?->amountDue()), 2);
    }

    public function paid(): float
    {
        return round($this->total() - $this->amountDue(), 2);
    }

    /** Paid, Part paid, Unpaid, Overdue or Cancelled. */
    public function statusLabel(?string $today = null): string
    {
        $today ??= now('Asia/Karachi')->toDateString();

        return match (true) {
            $this->isCancelled() => 'Cancelled',
            $this->amountDue() <= 0 => 'Paid',
            $this->due_on->toDateString() < $today => 'Overdue',
            $this->paid() > 0 => 'Part paid',
            default => 'Unpaid',
        };
    }

    public function statusVariant(?string $today = null): string
    {
        return match ($this->statusLabel($today)) {
            'Paid' => 'success',
            'Overdue' => 'danger',
            'Part paid' => 'warning',
            default => 'neutral',
        };
    }
}
