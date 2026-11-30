<?php

namespace App\Models;

use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something waiting for a family's next fee voucher (App\Actions\FeeVouchers):
 * a one-off charge, a late fine, or a concession. A voucher that bills it
 * marks it billed with its sale; cancelling or reissuing that voucher puts it
 * back to pending. This is how a voucher already issued is changed without
 * editing a bill.
 */
class FeeCharge extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'student_id', 'kind', 'fee_head_id', 'description', 'amount', 'status', 'sale_id', 'fee_voucher_id', 'user_id'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'kind' => FeeChargeKind::class,
            'status' => FeeChargeStatus::class,
            'amount' => 'decimal:2',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function isPending(): bool
    {
        return $this->status === FeeChargeStatus::Pending;
    }
}
