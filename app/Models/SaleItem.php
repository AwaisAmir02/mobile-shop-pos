<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\PtaStatus;
use App\Enums\QuantityUnit;
use App\Enums\WarrantyType;
use App\Models\Concerns\BelongsToShop;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleItem extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = [
        'shop_id',
        'sale_id',
        'product_id',
        'stock_in_id',
        'product_name',
        'product_type',
        'line_kind',
        'service_item_id',
        'performed_by',
        'membership_plan_id',
        'membership_id',
        // Education group: a fee line's child, head and month.
        'student_id',
        'fee_head_id',
        'fee_period',
        'batch_id',
        // Food group: the menu item and the order line a menu line billed, and what its recipe really cost.
        'menu_item_id',
        'food_order_item_id',
        'line_cost',
        'serial_number',
        'pta_status',
        'warranty_months',
        'warranty_type',
        'unit_price',
        'list_price',
        'price_tier',
        'cost_price',
        'quantity',
        'unit',
        'pack_name',
        'pack_size',
        'discount_amount',
        'promotion_id',
        'promotion_name',
        'promotion_discount',
        'line_total',
    ];

    protected $attributes = ['unit' => 'piece', 'line_kind' => 'product'];

    /**
     * The pack a product line was sold in, kept only when the line really is
     * whole packs of it (a piece count that divides exactly).
     *
     * @return array{pack_name: ?string, pack_size: ?int}
     */
    public static function packAttributes(?string $name, mixed $size, mixed $quantity): array
    {
        $size = (int) $size;
        $quantity = Quantity::normalize($quantity);
        $name = $name !== null ? mb_substr(trim($name), 0, 20) : null;

        return $name !== null && $name !== '' && $size > 1 && is_int($quantity) && $quantity > 0 && $quantity % $size === 0
            ? ['pack_name' => $name, 'pack_size' => $size]
            : ['pack_name' => null, 'pack_size' => null];
    }

    /**
     * "3 strips" when this line was sold in whole packs; null otherwise. A
     * line split across batches can hold part of a pack, which reads as
     * "part of a strip sale".
     */
    public function packLabel(): ?string
    {
        if ($this->pack_name === null || (int) $this->pack_size < 2) {
            return null;
        }

        $quantity = Quantity::normalize($this->quantity);

        return is_int($quantity) && $quantity % (int) $this->pack_size === 0
            ? Product::countLabel($this->pack_name, intdiv($quantity, (int) $this->pack_size))
            : 'part of a '.mb_strtolower($this->pack_name).' sale';
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class)->withoutGlobalScopes();
    }

    /** "Eid Sale: Rs 56.00 off" when a promotion took something off this line. */
    public function promotionNote(): ?string
    {
        return $this->promotion_name !== null && (float) $this->promotion_discount > 0
            ? $this->promotion_name.': Rs '.number_format((float) $this->promotion_discount, 2).' off'
            : null;
    }

    /** Its quantity taken back by active returns. */
    public function returnedQuantity(): int|float
    {
        return \App\Support\Quantity::normalize(SaleReturnItem::withoutGlobalScopes()
            ->where('sale_item_id', $this->id)
            ->whereIn('sale_return_id', SaleReturn::withoutGlobalScopes()->where('status', 'active')->select('id'))
            ->sum('quantity'));
    }

    /** Its value taken back by active returns. */
    public function returnedValue(): float
    {
        return round((float) SaleReturnItem::withoutGlobalScopes()
            ->where('sale_item_id', $this->id)
            ->whereIn('sale_return_id', SaleReturn::withoutGlobalScopes()->where('status', 'active')->select('id'))
            ->sum('value'), 2);
    }

    /**
     * What this line cost: a recipe line's exact cost (Food group, line_cost),
     * else unit cost x quantity; null when the line has no cost.
     */
    public function lineCost(): ?float
    {
        if ($this->line_cost !== null) {
            return (float) $this->line_cost;
        }

        return $this->cost_price !== null ? \App\Support\Quantity::money($this->cost_price, $this->quantity) : null;
    }

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'taxable_value' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'list_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'line_cost' => 'decimal:2',
            'quantity' => QuantityCast::class,
            'unit' => QuantityUnit::class,
            'discount_amount' => 'decimal:2',
            'promotion_discount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'warranty_months' => 'integer',
            'warranty_type' => WarrantyType::class,
            'pta_status' => PtaStatus::class,
            // Trade when sold at a wholesale customer's trade price (PriceTiers), else null.
            'price_tier' => \App\Enums\PriceTier::class,
            // Product unless App\Actions\ServiceLines put it on the sale.
            'line_kind' => \App\Enums\SaleLineKind::class,
            'fee_period' => 'date',
        ];
    }

    /**
     * The warranty and IMEI/serial to freeze on a line selling $product. An edit
     * keeps what the line already had, so changing the product's default later
     * never changes a warranty already given.
     *
     * @return array{serial_number: ?string, pta_status: ?PtaStatus, warranty_months: ?int, warranty_type: ?WarrantyType}
     */
    public static function warrantyAttributesFor(Product $product, ?self $previous = null): array
    {
        if ($previous !== null) {
            return self::frozenFrom($previous);
        }

        $serial = trim((string) ($product->details['imei'] ?? ''));

        return [
            'serial_number' => $serial !== '' ? mb_substr($serial, 0, 50) : null,
            'pta_status' => $product->ptaStatus(),
            'warranty_months' => $product->warranty_months ?: null,
            'warranty_type' => $product->warranty_months ? ($product->warranty_type ?? WarrantyType::Brand) : null,
        ];
    }

    /**
     * What a line already froze (warrantyAttributesFor), for its replacement on an edit.
     *
     * @return array{serial_number: ?string, pta_status: ?PtaStatus, warranty_months: ?int, warranty_type: ?WarrantyType}
     */
    public static function frozenFrom(self $line): array
    {
        return [
            'serial_number' => $line->serial_number,
            'pta_status' => $line->pta_status,
            'warranty_months' => $line->warranty_months,
            'warranty_type' => $line->warranty_type,
        ];
    }

    public function hasWarranty(): bool
    {
        return (int) $this->warranty_months > 0;
    }

    /** The last day of cover: sold on 15 Jan with 12 months runs to 14 Jan next year. */
    public function warrantyEndsOn(\Carbon\CarbonInterface $soldOn): ?\Carbon\CarbonImmutable
    {
        return $this->hasWarranty()
            ? \Carbon\CarbonImmutable::parse($soldOn->toDateString())->addMonthsNoOverflow($this->warranty_months)->subDay()
            : null;
    }

    public function wasPriceOverridden(): bool
    {
        return $this->list_price !== null && (float) $this->list_price !== (float) $this->unit_price;
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function stockIn(): BelongsTo
    {
        return $this->belongsTo(StockIn::class);
    }
}
