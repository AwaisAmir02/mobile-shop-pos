<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Models\ClientLogin;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\Billing\BillingCycle;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Who at an agency's client can sign in to its client portal, and where. The ShipperAccess pattern, with logins of its own. */
class ClientAccess
{
    /** @param  array{name?: ?string, login?: ?string, password?: ?string, is_active?: bool}  $data  password: blank keeps the old one */
    public static function saveLogin(Customer $client, array $data, ?ClientLogin $login = null): ClientLogin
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
        } elseif (ClientLogin::withoutGlobalScopes()->where('shop_id', $client->shop_id)->where('login', $typed)->whereKeyNot($login?->id ?? 0)->exists()) {
            $errors['login'] = 'Another client login already uses this.';
        }

        if ($password === '' ? $login === null : mb_strlen($password) < 8) {
            $errors['password'] = 'At least 8 characters.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $login ??= new ClientLogin(['shop_id' => $client->shop_id, 'customer_id' => $client->id]);
        $login->fill(['name' => $name, 'login' => $typed, 'is_active' => $data['is_active'] ?? true] + ($password !== '' ? ['password' => $password] : []))->save();

        return $login;
    }

    /** A phone number however it is typed, or an email in small letters. */
    public static function normalLogin(string $typed): string
    {
        return ShipperAccess::normalLogin($typed);
    }

    /** Its plan has the portal and the projects it shows. */
    public static function offered(Shop $shop): bool
    {
        return $shop->usesTool(CompanyTool::ClientPortal) && $shop->usesTool(CompanyTool::Projects);
    }

    /** The agency is open, paid up, and offers the portal. */
    public static function isOpen(?Shop $shop): bool
    {
        return $shop !== null && $shop->status()->signInMessage() === null && self::offered($shop) && ! app(BillingCycle::class)->locked($shop);
    }

    /** The code in the agency's portal address, made the first time it is asked for. */
    public static function portalCode(Shop $shop): string
    {
        if ($shop->client_portal_code === null) {
            $base = Str::limit(Str::slug($shop->name) ?: 'agency', 30, '');
            $code = $base;

            while (Shop::where('client_portal_code', $code)->exists()) {
                $code = $base.'-'.random_int(100, 9999);
            }

            $shop->forceFill(['client_portal_code' => $code])->save();
        }

        return $shop->client_portal_code;
    }

    public static function portalUrl(Shop $shop): string
    {
        return route('client.login', self::portalCode($shop));
    }
}
