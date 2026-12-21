<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\HasCancellation;
use Illuminate\Database\Eloquent\Model;

/** Money held for someone else, being paid over to them: from salaries, or the tax a courier withheld from its shippers' COD (KIND_COD). Cancelled, never edited. */
class WithholdingPayment extends Model
{
    use BelongsToShop, HasCancellation;

    /** kind: null is salaries. */
    public const KIND_COD = 'cod';

    protected $fillable = ['shop_id', 'user_id', 'kind', 'amount', 'paid_on', 'payment_method', 'shop_account_id', 'note', 'status', 'cancelled_at', 'cancelled_by', 'cancel_reason'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date', 'status' => RecordStatus::class, 'cancelled_at' => 'datetime'];
    }
}
