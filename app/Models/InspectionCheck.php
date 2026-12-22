<?php

namespace App\Models;

use App\Enums\CheckKind;
use App\Enums\InspectionStage;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/** One check on a product's inspection plan (App\Actions\InspectionPlans). */
class InspectionCheck extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'product_id', 'stage', 'name', 'kind', 'min', 'max', 'unit', 'position'];

    protected function casts(): array
    {
        return ['stage' => InspectionStage::class, 'kind' => CheckKind::class, 'min' => 'float', 'max' => 'float'];
    }

    /** The limits as words: "10-12 mm", "at least 10 mm". */
    public function limits(): string
    {
        $unit = $this->unit !== null ? ' '.$this->unit : '';
        $n = fn (?float $value) => rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');

        return match (true) {
            $this->kind === CheckKind::PassFail => 'Pass or fail',
            $this->min !== null && $this->max !== null => $n($this->min).'–'.$n($this->max).$unit,
            $this->min !== null => 'at least '.$n($this->min).$unit,
            $this->max !== null => 'at most '.$n($this->max).$unit,
            default => 'Measured'.$unit,
        };
    }
}
