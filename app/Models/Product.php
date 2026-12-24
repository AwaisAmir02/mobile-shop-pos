<?php

namespace App\Models;

use App\Casts\QuantityCast;
use App\Enums\FbrSaleType;
use App\Enums\PtaStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\QuantityUnit;
use App\Enums\SimForm;
use App\Enums\SimType;
use App\Enums\WarrantyType;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasImage;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class Product extends Model
{
    use BelongsToShop, HasImage {
        imageUrl as ownImageUrl;
    }

    public const LOW_STOCK_THRESHOLD = 5;

    protected $fillable = [
        'shop_id',
        'product_group_id',
        'variant_label',
        'variant_size',
        'variant_colour',
        'type',
        'name',
        'barcode',
        'generic_name',
        'drap_reg_no',
        'rx_control',
        'image_path',
        'price',
        'cost_price',
        // A factory's labour and overhead per unit made (Company group P1, ProductionRuns).
        'conversion_cost',
        'wholesale_price',
        'stock_quantity',
        'unit',
        'hs_code',
        'fbr_sale_type',
        'fbr_uom',
        'shelf_life_days',
        'warranty_months',
        'warranty_type',
        'pack_name',
        'pack_size',
        'pack_price',
        'outer_pack_name',
        'outer_pack_size',
        'outer_pack_price',
        'whatsapp_listed',
        'archived_at',
        'details',
        // Purchase suggestions (SharedTool::PurchaseSuggestions): reorder at or below this; who it's bought from.
        'reorder_level',
        'reorder_up_to',
        'usual_vendor_id',
    ];

    protected $attributes = ['unit' => 'piece', 'conversion_cost' => 0];

    protected function casts(): array
    {
        return [
            'fbr_sale_type' => FbrSaleType::class,
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'conversion_cost' => 'decimal:2',
            'wholesale_price' => 'decimal:2',
            'stock_quantity' => QuantityCast::class,
            'reorder_level' => QuantityCast::class,
            'reorder_up_to' => QuantityCast::class,
            'unit' => QuantityUnit::class,
            'shelf_life_days' => 'integer',
            'warranty_months' => 'integer',
            'warranty_type' => WarrantyType::class,
            'pack_size' => 'integer',
            'pack_price' => 'decimal:2',
            'outer_pack_size' => 'integer',
            'outer_pack_price' => 'decimal:2',
            'whatsapp_listed' => 'boolean',
            'archived_at' => 'datetime',
            'details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Every save, whichever screen or service it came from.
        static::saving(function (Product $product) {
            $product->enforceUnitRules();

            if ($product->isDirty('generic_name')) {
                $product->generic_name = self::normalizeGenericName($product->generic_name);
            }

            // A label typed by hand: size and colour follow it unless the caller set them.
            if ($product->isDirty('variant_label') && ! $product->isDirty('variant_size') && ! $product->isDirty('variant_colour')) {
                $product->forceFill($product->product_group_id !== null
                    ? \App\Services\ProductGroupService::optionColumns($product->variant_label)
                    : ['variant_size' => null, 'variant_colour' => null]);
            }
        });

        // Stock it starts with (the form, quick-create, an import) is its opening movement.
        static::created(fn (Product $product) => \App\Actions\StockMovements::opening($product));

        static::updated(function (Product $product) {
            if ($product->archived_at !== null && $product->stock_quantity > 0) {
                $product->archived_at = null;
                $product->saveQuietly();
            }
        });
    }

    /**
     * "paracetamol  500 MG" and "Paracetamol 500mg" are the same salt and
     * strength, so they're stored alike and match as substitutes. Spacing
     * and a space before the unit are tidied; the shop's own wording stays.
     */
    public static function normalizeGenericName(?string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));

        if ($name === '') {
            return null;
        }

        $name = preg_replace_callback('/(\d)\s*(mg|mcg|µg|g|ml|iu|%)(?![a-z])/iu', fn ($m) => $m[1].mb_strtolower($m[2]), $name);

        return mb_substr($name, 0, 150);
    }

    protected function enforceUnitRules(): void
    {
        $unit = $this->unit ?? QuantityUnit::Piece;

        if ($unit->allowsDecimals()) {
            if (in_array($this->type, QuantityUnit::PIECE_ONLY_TYPES, true) || ! empty($this->details['imei'])) {
                throw ValidationException::withMessages(['unit' => 'Mobiles, IMEI-tracked items and SIMs are sold by the piece.']);
            }

            // Ordering by weight on WhatsApp isn't offered, so a measured product can't be listed.
            $this->whatsapp_listed = false;
        }

        if ($this->exists && $this->isDirty('unit') && $this->unitIsLocked()) {
            throw ValidationException::withMessages(['unit' => "{$this->name} already has stock-in, sales or purchase order records, so its unit can't be changed."]);
        }

        if (($this->isDirty('stock_quantity') || $this->isDirty('unit')) && ! $unit->allowsDecimals() && ! Quantity::isWhole($this->stock_quantity)) {
            throw ValidationException::withMessages(['stock_quantity' => 'This product is sold by the piece, so its stock must be a whole number.']);
        }

        if ($this->product_group_id !== null && ($this->isDirty('unit') || $this->isDirty('product_group_id'))) {
            $groupUnit = ProductGroup::withoutGlobalScopes()->whereKey($this->product_group_id)->first()?->unit;

            if ($groupUnit !== null && $groupUnit !== $unit) {
                throw ValidationException::withMessages(['unit' => 'Every variant in a group has to use the same unit.']);
            }
        }
    }

    /**
     * Locked like its price once it has batches. Sales lock it too: cancelling
     * one puts its quantity back, which has to still make sense in this unit.
     * So does an open purchase order line.
     */
    public function unitIsLocked(): bool
    {
        return $this->hasBatches()
            || SaleItem::withoutGlobalScopes()->where('product_id', $this->id)->exists()
            || $this->hasOpenPoLine();
    }

    /** An order on the way was placed in this unit, and will be received in it. */
    public function hasOpenPoLine(): bool
    {
        return PoLine::withoutGlobalScopes()
            ->where('product_id', $this->id)
            ->whereHas('order', fn ($query) => $query->withoutGlobalScopes()->whereIn('status', collect(PurchaseOrderStatus::cases())->filter->locksProductUnit()->pluck('value')))
            ->exists();
    }

    /**
     * Whether this product can have a pack (carton, dozen…): only things
     * counted in whole pieces, and not one-off units like IMEI phones or SIMs.
     */
    public function canHavePack(): bool
    {
        return ! ($this->unit ?? QuantityUnit::Piece)->allowsDecimals()
            && ! in_array($this->type, QuantityUnit::PIECE_ONLY_TYPES, true)
            && empty($this->details['imei']);
    }

    public function hasPack(): bool
    {
        return $this->pack_name !== null && (int) $this->pack_size > 1 && $this->canHavePack();
    }

    /** What one pack sells for: its own price if set, else that many pieces. */
    public function packSellingPrice(): float
    {
        return $this->pack_price !== null ? (float) $this->pack_price : round((float) $this->price * (int) $this->pack_size, 2);
    }

    /** "2 cartons" / "1 dozen". */
    public function packLabel(int $packs = 1): string
    {
        $name = mb_strtolower((string) $this->pack_name);

        return $packs.' '.($packs === 1 || $name === 'dozen' ? $name : \Illuminate\Support\Str::plural($name));
    }

    /** "Carton of 24". */
    public function packDescription(): string
    {
        return ucfirst((string) $this->pack_name).' of '.(int) $this->pack_size;
    }

    /** An outer pack (a box) holds several packs (strips); only on top of a pack. */
    public function hasOuterPack(): bool
    {
        return $this->hasPack() && $this->outer_pack_name !== null && (int) $this->outer_pack_size > 1;
    }

    /** Pieces in one outer pack: 3 strips of 10 is 30. */
    public function outerPackPieces(): int
    {
        return (int) $this->pack_size * (int) $this->outer_pack_size;
    }

    /** What one outer pack sells for: its own price if set, else that many packs. */
    public function outerPackSellingPrice(): float
    {
        return $this->outer_pack_price !== null ? (float) $this->outer_pack_price : round($this->packSellingPrice() * (int) $this->outer_pack_size, 2);
    }

    /** "2 boxes". */
    public function outerPackLabel(int $count = 1): string
    {
        return self::countLabel($this->outer_pack_name, $count);
    }

    /** "Box of 3 strips (30)". */
    public function outerPackDescription(): string
    {
        return ucfirst((string) $this->outer_pack_name).' of '.$this->packLabel((int) $this->outer_pack_size).' ('.$this->outerPackPieces().')';
    }

    /** "1 strip", "3 strips", "2 dozen". */
    public static function countLabel(?string $name, int $count): string
    {
        $name = mb_strtolower((string) $name);

        return $count.' '.($count === 1 || $name === 'dozen' ? $name : \Illuminate\Support\Str::plural($name));
    }

    public function canUseMeasuredUnits(): bool
    {
        return ! in_array($this->type, QuantityUnit::PIECE_ONLY_TYPES, true) && empty($this->details['imei']);
    }

    /** "1.5 kg" of stock; a piece count is just the number. */
    /**
     * The stock to show where it's being looked at (Round B, B3): the branch
     * picked in the switcher, with stock kept per branch; else the shop's whole
     * stock as always. A list loaded withHeldAt() has it already; otherwise
     * it's counted here. Selling and alerts never use it: they say whose stock.
     */
    public function stockHere(): int|float
    {
        if (array_key_exists('held_here', $this->attributes)) {
            return \App\Support\Quantity::normalize($this->attributes['held_here'] ?? 0);
        }

        return \App\Support\BranchStock::held($this, \App\Support\BranchStock::viewingPool((int) $this->shop_id));
    }

    public function stockLabel(): string
    {
        return $this->unit->amount($this->stockHere());
    }

    /**
     * Loads stockHere() for a list in its one query: what $pool's batches hold,
     * or the shop's stock when $pool is null (BranchStock::viewingPool()).
     */
    public function scopeWithHeldAt(Builder $query, ?int $pool): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        if ($pool === null) {
            $query->addSelect(\Illuminate\Support\Facades\DB::raw($query->qualifyColumn('stock_quantity').' as held_here'));

            return;
        }

        [$sql, $bindings] = \App\Support\BranchStock::heldSql($pool);
        $query->selectRaw($sql.' as held_here', $bindings);
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function canBeArchived(): bool
    {
        return ! $this->isArchived() && $this->stock_quantity <= 0;
    }

    public function mainCategory(): BelongsTo
    {
        return $this->belongsTo(MainCategory::class, 'type', 'slug');
    }

    /** Its routing (App\Actions\Routings), in order. */
    public function routingSteps(): HasMany
    {
        return $this->hasMany(RoutingStep::class)->withoutGlobalScopes()->orderBy('position')->orderBy('id');
    }

    public function stockIns(): HasMany
    {
        return $this->hasMany(StockIn::class);
    }

    /** Who it is usually bought from (purchase suggestions); null falls back to the last Stock In's vendor. */
    public function usualVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'usual_vendor_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'product_group_id');
    }

    public function isVariant(): bool
    {
        return $this->product_group_id !== null;
    }

    /** IMEI-tracked mobiles and legacy SIMs are one physical unit per row. */
    public function canHaveVariants(): bool
    {
        return ! in_array($this->type, ProductGroup::EXCLUDED_TYPES, true) && empty($this->details['imei']);
    }

    /** A variant with no photo of its own shows its group's. */
    public function imageUrl(): ?string
    {
        return $this->ownImageUrl() ?? ($this->product_group_id !== null ? $this->group?->imageUrl() : null);
    }

    /**
     * Narrows to one row per variant group among $matching (the same filters,
     * as a fresh query); products with no group are unaffected.
     */
    public function scopeOneRowPerGroup(Builder $query, Builder $matching): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereNull('products.product_group_id')
            ->orWhereIn('products.id', $matching
                ->whereNotNull('products.product_group_id')
                ->selectRaw('MIN(products.id)')
                ->groupBy('products.product_group_id')));
    }

    /**
     * Whether this product's shop sells by expiry date. Read from the shop
     * directly: ShopScope only applies when someone is signed in, and the
     * WhatsApp webhook and order acceptance reach here without a user.
     */
    public function sellsByExpiry(): bool
    {
        return (bool) Shop::whereKey($this->shop_id)->value('expiry_tracking_enabled');
    }

    /** Stock that can be sold: everything except what sits in expired batches. $pool: a branch's stock (BranchStock::pool()), or the shop's. */
    public function sellableStock(?int $pool = null): int|float
    {
        $held = \App\Support\BranchStock::held($this, $pool);

        if (! $this->sellsByExpiry()) {
            return $held;
        }

        $expired = StockIn::availableBatchesFor($this->id, $pool, true)->where('expiry_date', '<', BatchExpiry::today())->get(['id', 'quantity_remaining'])->pluck('quantity_remaining');

        return max(0, Quantity::subtract($held, Quantity::sum($expired)));
    }

    /** Leaves out products with stock left, all of it in expired batches. Out-of-stock products stay. */
    public function scopeNotEntirelyExpired(Builder $query): void
    {
        $query->whereRaw('NOT (products.stock_quantity > 0 AND products.stock_quantity <= (SELECT COALESCE(SUM(expiring.quantity_remaining), 0) FROM stock_ins AS expiring WHERE expiring.product_id = products.id AND expiring.expiry_date < ?))', [BatchExpiry::today()]);
    }

    /**
     * What an online store can be offered: whole-piece products in normal sale.
     * blocksOnlinePublishing() says the same for one product, with the reason.
     */
    public function scopePublishableOnline(Builder $query): void
    {
        $query->where('products.unit', QuantityUnit::Piece->value)
            ->whereNull('products.archived_at')
            ->where('products.type', '!=', 'sim')
            ->where(fn (Builder $q) => $q->whereNull('products.details->imei')->orWhere('products.details->imei', ''));
    }

    public function blocksOnlinePublishing(): ?string
    {
        return match (true) {
            $this->unit !== QuantityUnit::Piece => 'it\'s sold by weight or length',
            $this->isArchived() => 'it\'s archived',
            $this->type === 'sim' => 'SIMs aren\'t offered online',
            ! empty($this->details['imei']) => 'it\'s IMEI-tracked',
            default => null,
        };
    }

    /**
     * currentSellingPrice() for many products in one query: the next
     * batch to sell's price, else the product's own.
     *
     * @param  Collection<int, Product>  $products
     * @return array<int, float> keyed by product id
     */
    public static function sellingPricesFor(Collection $products, ?int $pool = null): array
    {
        $batches = StockIn::query()
            ->whereIn('product_id', $products->pluck('id'))
            ->when($pool !== null, fn ($query) => $query->where('branch_id', $pool))
            ->where('quantity_remaining', '>', 0)
            ->inSellOrder($products->isNotEmpty() && $products->first()->sellsByExpiry())
            ->get(['id', 'product_id', 'selling_price'])
            ->unique('product_id')
            ->keyBy('product_id');

        return $products->mapWithKeys(function (Product $product) use ($batches) {
            $batchPrice = $batches->get($product->id)?->selling_price;

            return [$product->id => $batchPrice !== null ? (float) $batchPrice : (float) $product->price];
        })->all();
    }

    /** $pool: a branch's batches (BranchStock::pool()), or null for the shop's. */
    public function nextBatchToSell(?int $pool = null): ?StockIn
    {
        return StockIn::availableBatchesFor($this->id, $pool, $this->sellsByExpiry())->first();
    }

    /** Stock a document brought in. A branch's opening stock (Round B) is the stock typed on the product, not a batch of its own. */
    public function hasBatches(): bool
    {
        return $this->stockIns()->received()->exists();
    }

    public function currentSellingPrice(?int $pool = null): float
    {
        $batch = $this->nextBatchToSell($pool);

        return $batch?->selling_price !== null ? (float) $batch->selling_price : (float) $this->price;
    }

    public function currentCostPrice(?int $pool = null): ?float
    {
        $batch = $this->nextBatchToSell($pool);

        // A branch's opening stock costs what the product does (Round B).
        if ($batch !== null && ! $batch->isOpening()) {
            return $batch->cost_price !== null ? (float) $batch->cost_price : null;
        }

        return $this->cost_price !== null ? (float) $this->cost_price : null;
    }

    /** The badges: out of stock or low where it's being looked at (stockHere()); the owner's email stays shop-wide (LowStockAlerts). */
    public function isOutOfStock(): bool
    {
        return $this->stockHere() <= 0;
    }

    public function isLowStock(): bool
    {
        return self::isLowQuantity($this->stockHere());
    }

    public static function isLowQuantity(int|float $quantity): bool
    {
        return $quantity > 0 && $quantity <= self::LOW_STOCK_THRESHOLD;
    }

    /**
     * The Main Category's own display name, except for legacy SIM products —
     * SIM stopped being a Main Category (or a creatable product type) before
     * Main Categories existed, so no row can ever represent it.
     */
    public function typeLabel(): string
    {
        if ($this->type === 'sim') {
            return 'SIM / eSIM';
        }

        return $this->mainCategory?->name ?? ucfirst($this->type);
    }

    /** A phone's PTA status as recorded when it came in; null when not recorded or not a phone. */
    public function ptaStatus(): ?PtaStatus
    {
        return $this->type === 'mobile' ? PtaStatus::tryFrom((string) ($this->details['pta'] ?? '')) : null;
    }

    public function summaryLine(): string
    {
        return match ($this->type) {
            'mobile' => trim(
                ($this->details['brand'] ?? '').' '.($this->details['model'] ?? '')
            ).(($this->details['imei'] ?? null) ? ' · IMEI '.$this->details['imei'] : '')
                .($this->ptaStatus() ? ' · '.$this->ptaStatus()->label() : ''),

            'sim' => collect([
                isset($this->details['sim_type']) ? SimType::from($this->details['sim_type'])->label() : null,
                isset($this->details['sim_form']) ? SimForm::from($this->details['sim_form'])->label() : null,
                $this->details['network'] ?? null,
            ])->filter()->implode(' · '),

            default => $this->details['category'] ?? '',
        };
    }
}
