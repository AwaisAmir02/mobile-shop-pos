<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A certificate, photo or report kept with an inspection, on the deliverables disk. */
class InspectionFile extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'inspection_id', 'path', 'file_name', 'file_size', 'user_id'];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }
}
