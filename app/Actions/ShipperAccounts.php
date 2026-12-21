<?php

namespace App\Actions;

use App\Enums\ShipperBilling;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\ShipperAccount;
use App\Models\Shop;
use App\Services\WhatsApp\CustomerMessenger;
use Illuminate\Validation\ValidationException;

/** A shipper's terms (Courier group C1): how they pay, their own rate card, whether their receivers confirm with a code. */
class ShipperAccounts
{
    /** @param  array{billing?: ?string, rate_card_id?: mixed, otp_required?: bool, pickup_address?: ?string, payout_details?: ?string, branch_id?: mixed}  $data */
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
            throw ValidationException::withMessages(['otp_required' => 'Connect WhatsApp under Settings › Integrations first: the code goes out from your number.']);
        }

        // In a network: the branch their own bookings go to (Courier Network). Null is head office.
        $branchId = filled($data['branch_id'] ?? null) ? ParcelHubs::branch($customer->shop_id, (int) $data['branch_id'], 'branch_id')->id : null;
        $text = fn (string $key) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, 255) : null;
        $account = ShipperAccount::of($customer);
        $account->fill([
            'shop_id' => $customer->shop_id, 'branch_id' => $branchId, 'billing' => $billing, 'rate_card_id' => $cardId, 'otp_required' => (bool) ($data['otp_required'] ?? false),
            'pickup_address' => $text('pickup_address'), 'payout_details' => $text('payout_details'),
        ])->save();

        return $account;
    }

    public static function canSendCodes(int $shopId): bool
    {
        return (bool) Shop::find($shopId)?->whatsapp_messaging_enabled && CustomerMessenger::whatsappConnection($shopId) !== null;
    }
}
