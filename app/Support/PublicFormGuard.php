<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Keeps bots off the public, no-login forms (the booking page, the admission
 * form) without a session or a CSRF cookie, so a shop's own website can frame
 * them: a field people never fill, and a signed time from when the page was
 * shown that must be a few seconds old and a few hours young. Rate limits on
 * the routes do the rest.
 */
final class PublicFormGuard
{
    public const MIN_SECONDS = 3;

    public static function sign(string $purpose, string $key, int $issued): string
    {
        return hash_hmac('sha256', $purpose.'|'.$key.'|'.$issued, (string) config('app.key'));
    }

    public static function passes(Request $request, string $purpose, string $key, int $maxSeconds): bool
    {
        $issued = (int) $request->input('issued');
        $age = now()->timestamp - $issued;

        return blank($request->input('company')) && hash_equals(self::sign($purpose, $key, $issued), (string) $request->input('signature'))
            && $age >= self::MIN_SECONDS && $age <= $maxSeconds;
    }
}
