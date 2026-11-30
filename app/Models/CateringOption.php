<?php

namespace App\Models;

use App\Enums\CateringItemKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One menu proposal on a catering quote: a price per head, its dishes and any fixed extras. */
class CateringOption extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'catering_event_id', 'name', 'per_head_price', 'sort_order'];

    protected function casts(): array
    {
        return ['per_head_price' => 'decimal:2'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(CateringEvent::class, 'catering_event_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CateringOptionItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function extrasTotal(): float
    {
        return round($this->items->filter(fn (CateringOptionItem $i) => $i->kind === CateringItemKind::Extra)->sum(fn (CateringOptionItem $i) => (float) $i->amount), 2);
    }

    /** What it comes to for a headcount, before tax and service charge. */
    public function totalFor(int $guests): float
    {
        return round((float) $this->per_head_price * $guests + $this->extrasTotal(), 2);
    }
}
