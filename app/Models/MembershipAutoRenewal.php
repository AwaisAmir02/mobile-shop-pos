<?php

namespace App\Models;

use App\Enums\AutoRenewalStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One member's automatic renewal of a membership through the shop's Safepay
 * account (App\Actions\AutoRenewals). The reference is ours, sent to Safepay
 * and echoed on its webhooks; subscription_id is Safepay's own.
 */
class MembershipAutoRenewal extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'membership_plan_id', 'payment_gateway_connection_id', 'status', 'subscription_id',
        'failed_charges', 'last_charged_at', 'last_failed_at', 'stopped_reason'];

    protected $attributes = ['status' => 'pending', 'failed_charges' => 0];

    protected function casts(): array
    {
        return [
            'status' => AutoRenewalStatus::class,
            'failed_charges' => 'integer',
            'last_charged_at' => 'datetime',
            'last_failed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withoutGlobalScopes();
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id')->withoutGlobalScopes();
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(PaymentGatewayConnection::class, 'payment_gateway_connection_id')->withoutGlobalScopes();
    }

    public function charges(): HasMany
    {
        return $this->hasMany(AutoRenewalCharge::class)->withoutGlobalScopes();
    }
}
