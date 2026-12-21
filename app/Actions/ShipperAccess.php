<?php

namespace App\Actions;

use App\Enums\CourierTool;
use App\Models\CourierSetting;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\ShipperApiToken;
use App\Models\ShipperLogin;
use App\Services\Billing\BillingCycle;
use App\Support\PhoneNumber;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Who at a shipper can get in, and by what: portal logins and API keys (Courier Network N3). */
class ShipperAccess
{
    public const TOKEN_PREFIX = 'ship_';

    /** Live keys one shipper can have at once. */
    public const MAX_TOKENS = 5;

    /** @param  array{name?: ?string, login?: ?string, password?: ?string, is_active?: bool}  $data  password: blank keeps the old one */
    public static function saveLogin(Customer $shipper, array $data, ?ShipperLogin $login = null): ShipperLogin
    {
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        $typed = self::normalLogin((string) ($data['login'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'Whose login is this?';
        }

        if ($typed === '') {
            $errors['login'] = 'Enter a phone number or email.';
        } elseif (ShipperLogin::withoutGlobalScopes()->where('shop_id', $shipper->shop_id)->where('login', $typed)->whereKeyNot($login?->id ?? 0)->exists()) {
            $errors['login'] = 'Another shipper login already uses this.';
        }

        if ($password === '' ? $login === null : mb_strlen($password) < 8) {
            $errors['password'] = 'At least 8 characters.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $login ??= new ShipperLogin(['shop_id' => $shipper->shop_id, 'customer_id' => $shipper->id]);
        $login->fill(['name' => $name, 'login' => $typed, 'is_active' => $data['is_active'] ?? true] + ($password !== '' ? ['password' => $password] : []))->save();

        return $login;
    }

    /** A phone number however it is typed, or an email in small letters. */
    public static function normalLogin(string $typed): string
    {
        $typed = trim($typed);

        return mb_substr(mb_strtolower(! str_contains($typed, '@') && PhoneNumber::isPakistaniMobile($typed) ? PhoneNumber::normalize($typed) : $typed), 0, 120);
    }

    /** @return string the key itself, which nobody can see again */
    public static function createToken(Customer $shipper, ?string $name): string
    {
        if (ShipperApiToken::withoutGlobalScopes()->where('customer_id', $shipper->id)->whereNull('revoked_at')->count() >= self::MAX_TOKENS) {
            throw ValidationException::withMessages(['tokenName' => 'Up to '.self::MAX_TOKENS.' keys at a time. Turn off one that isn\'t used.']);
        }

        $plain = self::TOKEN_PREFIX.Str::random(40);
        ShipperApiToken::create(['shop_id' => $shipper->shop_id, 'customer_id' => $shipper->id, 'name' => mb_substr(trim((string) $name), 0, 60) ?: 'API key', 'token_hash' => ShipperApiToken::hash($plain), 'token_prefix' => substr($plain, 0, 10)]);

        return $plain;
    }

    public static function revokeToken(ShipperApiToken $token): void
    {
        $token->update(['revoked_at' => $token->revoked_at ?? now()]);
    }

    /** The live key and its shipper, or null for one that is wrong, turned off, or whose courier has stopped. */
    public static function byToken(string $plain): ?ShipperApiToken
    {
        $token = $plain === '' ? null : ShipperApiToken::withoutGlobalScopes()->where('token_hash', ShipperApiToken::hash($plain))->whereNull('revoked_at')->first();

        return $token !== null && $token->customer !== null && self::isOpen(Shop::find($token->shop_id), CourierTool::ShipperApi) ? $token : null;
    }

    /** The courier is open, paid up, and its plan has this. */
    public static function isOpen(?Shop $shop, CourierTool $tool): bool
    {
        return $shop !== null && $shop->status()->signInMessage() === null && $shop->usesTool($tool) && ! app(BillingCycle::class)->locked($shop);
    }

    /** The code in the courier's portal address, made the first time it is asked for. */
    public static function portalCode(Shop $shop): string
    {
        $settings = CourierSetting::of($shop->id);

        if ($settings->portal_code === null) {
            $base = Str::limit(Str::slug($shop->name) ?: 'courier', 30, '');
            $code = $base;

            while (CourierSetting::withoutGlobalScopes()->where('portal_code', $code)->exists()) {
                $code = $base.'-'.random_int(100, 9999);
            }

            $settings->fill(['portal_code' => $code])->save();
        }

        return $settings->portal_code;
    }

    public static function portalUrl(Shop $shop): string
    {
        return route('shipper.login', self::portalCode($shop));
    }
}
