<?php

namespace App\Actions;

use App\Enums\ShipperBilling;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\ShipperAccount;
use App\Models\Shop;
use App\Services\Sms\ParcelCodeSms;
use App\Services\WhatsApp\CustomerMessenger;
use Illuminate\Validation\ValidationException;

/** A shipper's terms (Courier group C1): how they pay, their own rate card, whether their receivers confirm with a code. */
class ShipperAccounts
{
    /** @param  array{billing?: ?string, rate_card_id?: mixed, otp_required?: bool, code_replaces_photo?: bool, pickup_address?: ?string, payout_details?: ?string, branch_id?: mixed}  $data */
    public static function save(Customer $customer, array $data): ShipperAccount
    {
        $billing = ShipperBilling::tryFrom((string) ($data['billing'] ?? ''));
        $cardId = filled($data['rate_card_id'] ?? null) ? (int) $data['rate_card_id'] : null;

        if ($billing === null) {
            throw ValidationException::withMessages(['billing' => 'Choose how they pay.']);
        }

        if ($cardId !== null && RateCard::withoutGlobalScopes()->where('shop_id', $customer->shop_id)->whereKey($cardId)->doesntExist()) {
            throw ValidationException::withMessages(['rate_card_id' => 'Choose one of your rate cards.']);
        }

        // Without WhatsApp no receiver could be sent a code, so every one of their deliveries would stop at the door.
        if (($data['otp_required'] ?? false) && ! ShipperAccount::of($customer)->otp_required && ! self::canSendCodes($customer->shop_id)) {
            throw ValidationException::withMessages([
                'otp_required' => 'Connect WhatsApp under Settings › Integrations first: the code goes out from your number (or by SMS, where that is switched on).',
            ]);
        }

        // In a network: the branch their own bookings go to (Courier Network). Null is head office.
        $branchId = filled($data['branch_id'] ?? null) ? ParcelHubs::branch($customer->shop_id, (int) $data['branch_id'], 'branch_id')->id : null;
        $text = fn (string $key) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, 255) : null;
        $account = ShipperAccount::of($customer);
        $account->fill([
            'shop_id' => $customer->shop_id, 'branch_id' => $branchId, 'billing' => $billing, 'rate_card_id' => $cardId, 'otp_required' => (bool) ($data['otp_required'] ?? false),
            'code_replaces_photo' => ($data['otp_required'] ?? false) && ($data['code_replaces_photo'] ?? false),
            'pickup_address' => $text('pickup_address'), 'payout_details' => $text('payout_details'),
        ])->save();

        return $account;
    }

    public static function canSendCodes(int $shopId): bool
    {
        return ((bool) Shop::find($shopId)?->whatsapp_messaging_enabled && CustomerMessenger::whatsappConnection($shopId) !== null)
            || app(ParcelCodeSms::class)->available($shopId);
    }

    /**
     * Whether the receiver gives the rider a code, and whether that stands in
     * for the photo: the shipper's terms, unless the booking chose for this
     * parcel (otp_required given). Asked for one parcel, it needs a way to send it.
     *
     * @return array{otp_required: bool, code_replaces_photo: bool}
     */
    public static function codesFor(Shop $shop, ?int $customerId, array $data): array
    {
        $account = $customerId !== null ? ShipperAccount::withoutGlobalScopes()->where('customer_id', $customerId)->first() : null;
        $asked = array_key_exists('otp_required', $data) && $data['otp_required'] !== null;
        $otp = $asked ? (bool) $data['otp_required'] : (bool) $account?->otp_required;

        if ($otp && ! $account?->otp_required && ! self::canSendCodes($shop->id)) {
            throw ValidationException::withMessages(['otp_required' => 'Codes go out on WhatsApp (or SMS where it is on). Connect WhatsApp under Settings › Integrations first.']);
        }

        return ['otp_required' => $otp, 'code_replaces_photo' => $otp && (bool) $account?->code_replaces_photo];
    }
}
