<?php

namespace App\Models;

use App\Enums\CheckResult;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One item on a job card's inspection checklist (App\Actions\JobChecklists). */
class JobCardCheck extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'job_card_id', 'label', 'position', 'result', 'note', 'checked_by', 'checked_at'];

    protected function casts(): array
    {
        return ['result' => CheckResult::class, 'position' => 'integer', 'checked_at' => 'datetime'];
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }
}
