<?php

namespace App\Models;

use App\Enums\QuantityUnit;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line of a quotation: a product from stock, or a line quoted by its description alone (product_id null). */
class QuotationLine extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['shop_id', 'quotation_id', 'product_id', 'description', 'quantity', 'unit', 'unit_price', 'discount', 'line_total'];

    protected $attributes = ['discount' => 0, 'unit' => 'piece'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'unit' => QuantityUnit::class, 'unit_price' => 'decimal:2', 'discount' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isProduct(): bool
    {
        return $this->product_id !== null;
    }
}
