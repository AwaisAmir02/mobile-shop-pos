<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A patient's time on one bed during an admission, at the room's rate then. A transfer closes one stay and opens the next. */
class BedStay extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'admission_id', 'bed_id', 'daily_rate', 'from_at', 'to_at'];

    protected function casts(): array
    {
        return ['daily_rate' => 'decimal:2', 'from_at' => 'datetime', 'to_at' => 'datetime'];
    }

    public function admission(): BelongsTo
    {
        return $this->belongsTo(Admission::class)->withoutGlobalScopes();
    }

    public function bed(): BelongsTo
    {
        return $this->belongsTo(Bed::class)->withoutGlobalScopes();
    }
}
