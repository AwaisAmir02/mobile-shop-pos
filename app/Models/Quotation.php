<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\QuotationKind;
use App\Enums\QuotationStatus;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A quotation or proforma invoice (Company group P1, App\Actions\Quotations):
 * what was offered to a customer, line by line, until it is accepted (it
 * becomes a sale, a sales order or a project), declined or cancelled. It
 * moves no stock and no money; the sales tax shown on it is worked out at
 * the shop's current rates when it is printed. One priced in a foreign
 * currency carries no sales tax, like the foreign bills it becomes.
 */
class Quotation extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = [
        'shop_id', 'number', 'customer_id', 'kind', 'quote_date', 'valid_until', 'status', 'subtotal', 'discount', 'currency', 'note', 'terms',
        'sale_id', 'sales_order_id', 'project_id', 'user_id', 'decided_at', 'cancel_reason',
    ];
    /**
     * Round B: recorded at a branch (where its stock moves from or to), but its
     * lists stay shop-wide until per-branch stock is switched on.
     */
    public static function appliesBranchScope(): bool
    {
        return false;
    }


    protected $attributes = ['kind' => 'quotation', 'status' => 'open', 'subtotal' => 0, 'discount' => 0];

    protected function casts(): array
    {
        return [
            'kind' => QuotationKind::class,
            'status' => QuotationStatus::class,
            'quote_date' => 'date',
            'valid_until' => 'date',
            'subtotal' => 'decimal:2',
            'discount' => 'decimal:2',
            'currency' => Currency::class,
            'decided_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(QuotationLine::class)->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** QT-0007, or PI-0007 for a proforma invoice. */
    public function reference(): string
    {
        return $this->kind->prefix().'-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isOpen(): bool
    {
        return $this->status === QuotationStatus::Open;
    }

    /** Open, and its valid-until date has passed. It can still be accepted if the customer agrees. */
    public function isExpired(): bool
    {
        return $this->isOpen() && $this->valid_until !== null && $this->valid_until->toDateString() < BatchExpiry::today();
    }

    /** What the quoted lines come to after the quotation's discount, before any tax. */
    public function netTotal(): float
    {
        return round(max(0.0, (float) $this->subtotal - (float) $this->discount), 2);
    }

    /** An amount in the quotation's currency: "USD 1,000.00" or "Rs 1,000.00". */
    public function money(float|string|null $amount): string
    {
        return $this->currency !== null ? $this->currency->format($amount) : 'Rs '.number_format((float) $amount, 2);
    }

    /** "USD", or "Rs" for rupees: for column headings and field labels. */
    public function currencyCode(): string
    {
        return $this->currency?->value ?? 'Rs';
    }

    public function statusLabel(): string
    {
        return $this->isExpired() ? 'Expired' : $this->status->label();
    }
}
