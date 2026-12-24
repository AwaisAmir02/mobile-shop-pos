<?php

namespace App\Models;

use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Models\Concerns\BelongsToShop;
use App\Models\Scopes\CourierBranchScope;
use App\Services\Billing\Entitlements;
use App\Support\PhoneNumber;
use App\Support\ReceiverRisk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A parcel a courier company carries for a shipper (Courier & Logistics
 * group, App\Actions\Consignments). Not to be confused with Shipment: that is
 * a shop's own parcel, sent through a courier, hanging off one of its sales.
 *
 * Its charges are quoted when it is booked and never recalculated once it
 * has gone out; what it was charged in the end is charged_amount. Its status
 * is only changed through Consignments::move(), which writes the history.
 */
class Consignment extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'branch_id', 'current_branch_id', 'destination_branch_id', 'tracking_number', 'customer_id', 'sender_name', 'sender_phone',
        'receiver_name', 'receiver_phone', 'receiver_address', 'courier_city_id', 'courier_zone_id', 'city_name',
        'reference', 'api_reference', 'contents', 'pieces', 'weight_grams', 'length_cm', 'width_cm', 'height_cm', 'charged_grams',
        'cod_amount', 'rate_card_id', 'delivery_charge', 'fuel_charge', 'cod_fee', 'return_charge', 'charged_amount', 'charged_on', 'cod_deposit_id', 'shipper_payout_id',
        'status', 'delivered_at', 'returned_at', 'special_instructions', 'sale_id', 'user_id', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        'courier_rider_id', 'run_sheet_id', 'courier_bag_id', 'courier_manifest_id', 'missing_since', 'forwarded_to', 'attempts', 'received_by', 'delivery_photo_path', 'photo_removed_at', 'otp_required', 'delivery_code', 'delivery_code_tries', 'delivery_code_sent_at',
        'code_replaces_photo', 'is_reverse', 'refusals',
    ];

    protected $attributes = ['status' => 'booked'];

    protected function casts(): array
    {
        return [
            'status' => ConsignmentStatus::class,
            'pieces' => 'integer', 'weight_grams' => 'integer', 'charged_grams' => 'integer',
            'length_cm' => 'decimal:1', 'width_cm' => 'decimal:1', 'height_cm' => 'decimal:1',
            'cod_amount' => 'decimal:2', 'delivery_charge' => 'decimal:2', 'fuel_charge' => 'decimal:2', 'cod_fee' => 'decimal:2',
            'return_charge' => 'decimal:2', 'charged_amount' => 'decimal:2', 'charged_on' => 'date',
            'delivered_at' => 'datetime', 'returned_at' => 'datetime', 'cancelled_at' => 'datetime',
            'missing_since' => 'datetime', 'forwarded_to' => CourierKey::class, 'attempts' => 'integer', 'photo_removed_at' => 'datetime', 'otp_required' => 'boolean', 'delivery_code' => 'encrypted', 'delivery_code_tries' => 'integer', 'delivery_code_sent_at' => 'datetime',
            'code_replaces_photo' => 'boolean', 'is_reverse' => 'boolean', 'refusals' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new CourierBranchScope(['branch_id', 'current_branch_id', 'destination_branch_id']));
        static::saving(function (self $parcel) {
            $parcel->receiver_phone_normalized = PhoneNumber::normalize($parcel->receiver_phone);
            $parcel->receiver_address_key = ReceiverRisk::addressKey($parcel->receiver_address, $parcel->city_name);
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(CourierCity::class, 'courier_city_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(CourierZone::class, 'courier_zone_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    /** Where it was last scanned; the branch that booked it until it leaves there. */
    public function currentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'current_branch_id')->withoutGlobalScopes();
    }

    /** The branch that delivers it. */
    public function destinationBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'destination_branch_id')->withoutGlobalScopes();
    }

    public function bag(): BelongsTo
    {
        return $this->belongsTo(CourierBag::class, 'courier_bag_id')->withoutGlobalScopes();
    }

    public function manifest(): BelongsTo
    {
        return $this->belongsTo(CourierManifest::class, 'courier_manifest_id')->withoutGlobalScopes();
    }

    /** The branch holding it, or null while it is on the road. */
    public function branchHoldingIt(): ?int
    {
        return $this->courier_manifest_id !== null || $this->missing_since !== null ? null : ($this->current_branch_id ?? $this->branch_id);
    }

    /** What is really at a branch: not on the road, missing or out with a rider. */
    public function scopeHeldAt(Builder $query, int $branchId): Builder
    {
        return $query->whereNull('courier_manifest_id')->whereNull('missing_since')->whereNull('run_sheet_id')
            ->where(fn (Builder $q) => $q->where('current_branch_id', $branchId)->orWhere(fn (Builder $q) => $q->whereNull('current_branch_id')->where('branch_id', $branchId)));
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class)->withoutGlobalScopes();
    }

    /** Who has it, or carried it last. */
    public function rider(): BelongsTo
    {
        return $this->belongsTo(CourierRider::class, 'courier_rider_id')->withoutGlobalScopes();
    }

    /** Its latest booking with a partner courier (App\Actions\ParcelForwards). */
    public function forward(): HasOne
    {
        return $this->hasOne(ConsignmentForward::class)->withoutGlobalScopes()->ofMany(['id' => 'max'], fn ($q) => $q->whereNull('cancelled_at'));
    }

    /** Whoever collected its cash: a partner courier, or the rider who delivered it. */
    public function collector(): string
    {
        return $this->forwarded_to?->label() ?? $this->rider?->name() ?? 'the rider';
    }

    /** Where its COD reached the office. */
    public function codDeposit(): BelongsTo
    {
        return $this->belongsTo(CodDeposit::class)->withoutGlobalScopes();
    }

    /** Where its COD was paid to the shipper. */
    public function shipperPayout(): BelongsTo
    {
        return $this->belongsTo(ShipperPayout::class)->withoutGlobalScopes();
    }

    /** The shop's date it was delivered on (Pakistan), or null. */
    public function deliveredOn(): ?string
    {
        return $this->delivered_at?->copy()->timezone(Entitlements::TIMEZONE)->toDateString();
    }

    public function events(): HasMany
    {
        return $this->hasMany(ConsignmentEvent::class)->orderBy('id');
    }

    /** Its details can still change, or the booking be cancelled: nobody has set out with it yet. */
    public function isStillOurs(): bool
    {
        return $this->status->canEdit() && $this->attempts === 0 && $this->courier_bag_id === null && $this->courier_manifest_id === null;
    }

    /** The shipper lets the receiver's code be the proof, so the rider needn't take a photo. */
    public function codeStandsInForPhoto(): bool
    {
        return $this->otp_required && $this->code_replaces_photo;
    }

    public function isWalkIn(): bool
    {
        return $this->customer_id === null;
    }

    /** What delivering it costs the shipper: the delivery charge, fuel and the COD fee. */
    public function deliveredCharge(): float
    {
        return round((float) $this->delivery_charge + (float) $this->fuel_charge + (float) $this->cod_fee, 2);
    }

    public function weightLabel(): string
    {
        return self::kilos($this->weight_grams);
    }

    public static function kilos(int $grams): string
    {
        return rtrim(rtrim(number_format($grams / 1000, 3), '0'), '.').' kg';
    }
}
