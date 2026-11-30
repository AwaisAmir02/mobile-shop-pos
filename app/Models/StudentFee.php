<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One student's own amount for a fee head, in place of the class amount: a
 * scholarship, a staff child, transport only for those who use it. 0 means
 * exempt. The student's concession % is not applied on top of it.
 */
class StudentFee extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'student_id', 'fee_head_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(FeeHead::class, 'fee_head_id');
    }
}
