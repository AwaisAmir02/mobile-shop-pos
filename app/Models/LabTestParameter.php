<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One value a test reports (Haemoglobin, g/dL, 12-16), with its reference range. */
class LabTestParameter extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['shop_id', 'lab_test_id', 'name', 'unit', 'range_low', 'range_high', 'range_text', 'sort_order'];

    protected function casts(): array
    {
        return ['range_low' => 'decimal:3', 'range_high' => 'decimal:3'];
    }
}
