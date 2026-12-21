<?php

namespace App\Models;

use App\Enums\RemittanceStatus;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A branch's cash sent to head office (App\Actions\CodRemittances): the COD of some deposits, and any other cash with it. */
class CodRemittance extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'branch_id', 'sent_on', 'cod_amount', 'other_amount', 'received_amount', 'received_on', 'payment_method', 'shop_account_id', 'note', 'status', 'user_id', 'received_by', 'cancelled_at', 'cancelled_by'];

    protected $attributes = ['status' => 'sent'];

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope);
    }

    protected function casts(): array
    {
        return ['sent_on' => 'date', 'received_on' => 'date', 'cod_amount' => 'decimal:2', 'other_amount' => 'decimal:2', 'received_amount' => 'decimal:2', 'status' => RemittanceStatus::class, 'cancelled_at' => 'datetime'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function shopAccount(): BelongsTo
    {
        return $this->belongsTo(ShopAccount::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(CodDeposit::class)->withoutGlobalScopes();
    }

    public function number(): string
    {
        return self::numberOf($this->id);
    }

    public static function numberOf(int $id): string
    {
        return 'CR-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function sentAmount(): float
    {
        return round((float) $this->cod_amount + (float) $this->other_amount, 2);
    }

    /** What left the branch for good: all of it while on its way, then what head office counted. */
    public function movedAmount(): float
    {
        return $this->status === RemittanceStatus::Received ? round((float) $this->received_amount, 2) : $this->sentAmount();
    }

    public function shortBy(): float
    {
        return $this->status === RemittanceStatus::Received ? round($this->sentAmount() - (float) $this->received_amount, 2) : 0.0;
    }
}
