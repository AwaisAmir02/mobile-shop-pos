<?php

namespace App\Models;

use App\Enums\ShipperBilling;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shipper's terms with the courier. Its customer record holds who they are; this holds how they are charged and paid. */
class ShipperAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'branch_id', 'billing', 'rate_card_id', 'otp_required', 'code_replaces_photo', 'pickup_address', 'payout_details'];

    protected $attributes = ['billing' => 'cod', 'otp_required' => false, 'code_replaces_photo' => false];

    protected function casts(): array
    {
        return ['billing' => ShipperBilling::class, 'otp_required' => 'boolean', 'code_replaces_photo' => 'boolean'];
    }

    /** The customer's terms, or the defaults (not saved): off their COD, the default rate card, no code. */
    public static function of(Customer $customer): self
    {
        return self::withoutGlobalScopes()->firstOrNew(['customer_id' => $customer->id], ['shop_id' => $customer->shop_id]);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function rateCard(): BelongsTo
    {
        return $this->belongsTo(RateCard::class);
    }
}
