<?php

namespace App\Models;

use App\Enums\LabKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A test the clinic offers (CBC, LFT, chest X-ray), its price and the parameters its result is entered by. */
class LabTest extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'kind', 'sample', 'price', 'is_active'];

    protected $attributes = ['kind' => 'lab', 'is_active' => true, 'price' => 0];

    protected function casts(): array
    {
        return ['kind' => LabKind::class, 'price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function parameters(): HasMany
    {
        return $this->hasMany(LabTestParameter::class)->orderBy('sort_order')->orderBy('id');
    }
}
