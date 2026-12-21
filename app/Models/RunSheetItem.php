<?php

namespace App\Models;

use App\Enums\RunOutcome;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One parcel on a run sheet, and how it ended. */
class RunSheetItem extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'run_sheet_id', 'consignment_id', 'is_return', 'outcome', 'reason', 'done_at'];

    protected function casts(): array
    {
        return ['is_return' => 'boolean', 'outcome' => RunOutcome::class, 'done_at' => 'datetime'];
    }

    public function sheet(): BelongsTo
    {
        return $this->belongsTo(RunSheet::class, 'run_sheet_id');
    }

    public function consignment(): BelongsTo
    {
        return $this->belongsTo(Consignment::class);
    }
}
