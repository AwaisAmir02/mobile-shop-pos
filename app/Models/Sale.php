<?php

namespace App\Models;

use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\TaxAuthority;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\BranchScope;
use App\Models\Scopes\ExcludesCancelledSalesScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sale extends Model
{
    use BelongsToShop, BelongsToBranch;

    protected $fillable = [
        'shop_id',
        'user_id',
        'customer_id',
        'source',
        'subtotal',
        'discount_amount',
        'delivery_charge',
        'total',
        'due_date',
        'credit_override_by',
        'credit_override_reason',
        'booker_id',
        'status',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        // Food group: the bill's service charge, the shop's own sales tax, the tip and whose it is, and its order.
        'service_charge',
        'tax_amount',
        'tax_rate',
        'tax_inclusive',
        // Company group P2: an export bill in a foreign currency, booked in rupees at exchange_rate.
        'currency',
        'exchange_rate',
        'foreign_total',
        'tip_amount',
        'tip_employee_id',
        'food_order_id',
        // Hospitals: a bill posted during an admission, part of its running bill.
        'admission_id',
    ];

    /** The columns' own defaults, so a sale just created reads 0 and not null. */
    protected $attributes = ['delivery_charge' => 0, 'service_charge' => 0, 'tax_amount' => 0, 'tax_inclusive' => false, 'tip_amount' => 0];

    protected static function booted(): void
    {
        static::addGlobalScope(new ExcludesCancelledSalesScope);
    }

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'delivery_charge' => 'decimal:2',
            'service_charge' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'tax_inclusive' => 'boolean',
            'tax_invoice_no' => 'integer',
            'fiscal_authority' => TaxAuthority::class,
            'currency' => \App\Enums\Currency::class,
            'exchange_rate' => 'decimal:4',
            'foreign_total' => 'decimal:2',
            'tip_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'due_date' => 'date',
            'status' => SaleStatus::class,
            'source' => SaleSource::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    /** Its reports to a tax authority: the bill, and its cancellation if it was cancelled. */
    public function fiscalSubmissions(): HasMany
    {
        return $this->hasMany(FiscalSubmission::class);
    }

    /** The instalment plan, if this sale was sold on one. See App\Support\InstallmentSchedule. */
    public function installments(): HasMany
    {
        return $this->hasMany(SaleInstallment::class)->orderBy('sequence');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(SaleRevision::class)->latest();
    }

    /** Its active returns, whichever branch took them back (cancelled ones are left out by their own scope). */
    /** Its lines in the prescription / controlled-drug register. */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(SalePrescription::class)->withoutGlobalScopes()->orderBy('serial_number');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class)->withoutGlobalScope(BranchScope::class);
    }

    public function hasReturns(): bool
    {
        if (array_key_exists('returns_count', $this->attributes)) {
            return (int) $this->attributes['returns_count'] > 0;
        }

        return $this->exists && $this->returns()->exists();
    }

    /** What returns have taken off the amount owed (the rest of their value was refunded). */
    public function returnedAgainstDue(): float
    {
        if (array_key_exists('returns_sum_due_reduction', $this->attributes)) {
            return (float) ($this->attributes['returns_sum_due_reduction'] ?? 0);
        }

        return $this->exists ? (float) $this->returns()->sum('due_reduction') : 0.0;
    }

    /** The value of everything returned from this sale. */
    public function returnedValue(): float
    {
        if (array_key_exists('returns_sum_value_total', $this->attributes)) {
            return (float) ($this->attributes['returns_sum_value_total'] ?? 0);
        }

        return $this->exists ? (float) $this->returns()->sum('value_total') : 0.0;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function isCancelled(): bool
    {
        return $this->status === SaleStatus::Cancelled;
    }

    /**
     * Route-model binding must still find a cancelled sale (the show page
     * and invoice download both need to render it, with a CANCELLED stamp)
     * — only the tenant ShopScope stays enforced here. Each route decides
     * for itself whether a cancelled sale is allowed past that
     * point (e.g. the edit screen explicitly rejects it after loading).
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->withoutGlobalScope(ExcludesCancelledSalesScope::class)
            // Round B: goods can come back at any branch, so the return screen finds a sale from any of them.
            ->when(request()->routeIs('sales.return') && self::returnsFromAnyBranch(), fn ($query) => $query->withoutGlobalScope(BranchScope::class))
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->first();
    }

    /**
     * With stock kept per branch a customer can bring goods back to any branch
     * (decision Q7): the return lands in that branch's stock (SaleReturns), so
     * the sale it's against is looked up across every branch. Otherwise only the
     * branch being worked in, as before. Still only the shop's own sales.
     */
    public static function findForReturn(int $id): ?self
    {
        return static::query()
            ->when(self::returnsFromAnyBranch(), fn ($query) => $query->withoutGlobalScope(BranchScope::class))
            ->find($id);
    }

    protected static function returnsFromAnyBranch(): bool
    {
        $shopId = auth()->user()?->shop_id;

        return $shopId !== null && \App\Support\BranchStock::isOn((int) $shopId);
    }

    public function invoiceNumber(): string
    {
        return 'INV-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public function amountPaid(): float
    {
        if (array_key_exists('payments_sum_amount', $this->attributes)) {
            return (float) ($this->attributes['payments_sum_amount'] ?? 0);
        }

        return (float) $this->payments()->sum('amount');
    }

    /**
     * The total, less payments, less what returns took off it. The total and
     * payments stay as they were; a return is its own dated document.
     */
    public function amountDue(): float
    {
        $returned = $this->returnedAgainstDue();

        // Exactly the old sum when nothing was returned.
        return $returned == 0.0
            ? max(0.0, (float) $this->total - $this->amountPaid())
            : max(0.0, round((float) $this->total - $this->amountPaid() - $returned, 2));
    }

    /**
     * Only sales that can still be owed: the same sums amountDue() reads,
     * compared in SQL, so a fully paid sale never leaves the database.
     * amountDue() is still the figure; this only narrows what is loaded.
     * (A sale with returns rounds in amountDue(), so the SQL test is wider.)
     *
     * The test is a WHERE over the same two sums, never a HAVING on the
     * withSum() aliases: a HAVING with no GROUP BY makes MySQL treat the
     * query as one group, which ONLY_FULL_GROUP_BY (strict mode) refuses.
     * withSum() stays because amountPaid() and returnedAgainstDue() read
     * its columns instead of querying again.
     */
    public function scopeOwing(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $paid = self::relationSum($query, 'payments', 'amount');
        $returned = self::relationSum($query, 'returns', 'due_reduction');
        $total = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('total'));

        return $query->withSum('payments', 'amount')->withSum('returns', 'due_reduction')
            ->whereRaw(
                $total.' - COALESCE(('.$paid->toSql().'), 0) - COALESCE(('.$returned->toSql().'), 0) > 0',
                [...$paid->getBindings(), ...$returned->getBindings()],
            );
    }

    /**
     * The sub-select withSum($relation, $column) adds as a column, built the
     * same way (Eloquent's withAggregate): the relation's own constraints and
     * the related model's global scopes, so a WHERE on it sees exactly the
     * figure the withSum() column holds.
     */
    protected static function relationSum(\Illuminate\Database\Eloquent\Builder $query, string $relation, string $column): \Illuminate\Database\Query\Builder
    {
        $related = \Illuminate\Database\Eloquent\Relations\Relation::noConstraints(fn () => $query->getModel()->{$relation}());
        $sum = 'sum('.$query->getQuery()->getGrammar()->wrap($related->getRelated()->qualifyColumn($column)).')';

        $sub = $related->getRelationExistenceQuery($related->getRelated()->newQuery(), $query, new \Illuminate\Database\Query\Expression($sum))
            ->setBindings([], 'select')
            ->mergeConstraintsFrom($related->getQuery())
            ->toBase();

        $sub->orders = null;
        $sub->setBindings([], 'order');

        return $sub;
    }

    /**
     * The sales a customer owes (O4): owing(), less any whose unpaid part is with a
     * courier as cash on delivery (Shipment::heldByCourier). That money is owed by
     * the courier until it pays out, so Udhaar, aging, the customer's statement,
     * reminders and receipts all leave it out. Only tracked parcels (cod_tracked,
     * online sellers) are ever held, so every other shop reads exactly as owing().
     */
    public function scopeOwedByCustomer(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->owing()->whereDoesntHave('shipments', fn ($shipments) => $shipments->heldByCourier());
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class);
    }

    /** Where it goes, for a sale taken by message or call (O1). */
    public function delivery(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SaleDelivery::class);
    }

    /** The transporter and bilty the goods went with (WholesaleTool::Bilty), when recorded. */
    public function transport(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(SaleDispatch::class);
    }

    /** The parcel holding this sale's cash on delivery, if a courier has it (O4). */
    public function heldByCourier(): ?Shipment
    {
        return $this->shipments()->heldByCourier()->latest('id')->first();
    }

    /** What the goods came to: the total without the delivery charge (O2). */
    public function goodsTotal(): float
    {
        return round((float) $this->total - (float) $this->delivery_charge, 2);
    }

    /** Past its due date with money still owed. */
    public function isOverdue(?string $today = null): bool
    {
        return $this->due_date !== null
            && $this->due_date->toDateString() < ($today ?? \App\Support\BatchExpiry::today())
            && $this->amountDue() > 0;
    }

    /** Who booked the order or made the sale on the route (W8), apart from who rang it up. */
    public function booker(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'booker_id');
    }

    public function schemeRedemptions(): HasMany
    {
        return $this->hasMany(SchemeRedemption::class);
    }

    public function creditOverrideUser(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_override_by');
    }

    public function paymentStatus(): string
    {
        if ($this->amountDue() <= 0.0) {
            return 'paid';
        }

        return $this->amountPaid() > 0.0 ? 'partial' : 'unpaid';
    }
}
