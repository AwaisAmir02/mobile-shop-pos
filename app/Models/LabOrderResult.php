<?php

namespace App\Models;

use App\Enums\LabFlag;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\GuardsSignedRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One parameter's result on a lab order, with the range it was read against then (kept, even if the test's range changes). */
class LabOrderResult extends Model
{
    use BelongsToShop, GuardsSignedRecord;

    public $timestamps = false;

    protected $fillable = ['shop_id', 'lab_order_id', 'lab_test_parameter_id', 'name', 'unit', 'value', 'range_low', 'range_high', 'range_text', 'flag', 'sort_order'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['value' => 'encrypted', 'flag' => LabFlag::class, 'range_low' => 'decimal:3', 'range_high' => 'decimal:3'];
    }

    /** @return list<string> */
    public function lockedFields(): array
    {
        return ['value', 'flag'];
    }

    /** Its order was reported (signed) before this save: a change is an amendment (LabOrders::amendResult). */
    public function wasLocked(): bool
    {
        return LabOrder::withoutGlobalScopes()->whereKey($this->lab_order_id)->whereNotNull('signed_at')->exists();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id')->withoutGlobalScopes();
    }

    /** "12 – 16", "Negative", or "". */
    public function rangeLabel(): string
    {
        if ($this->range_text) {
            return $this->range_text;
        }

        $low = $this->range_low === null ? null : rtrim(rtrim((string) $this->range_low, '0'), '.');
        $high = $this->range_high === null ? null : rtrim(rtrim((string) $this->range_high, '0'), '.');

        return match (true) {
            $low !== null && $high !== null => $low.' – '.$high,
            $low !== null => '≥ '.$low,
            $high !== null => '≤ '.$high,
            default => '',
        };
    }
}
