<?php

namespace App\Support;

use App\Enums\ShopScreen;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Two-step sign-in with an authenticator app, for users who can open
 * sensitive records. Built for any group: requiredFor() is the one rule, and
 * today it asks only one question, whether the user can open a clinic's or
 * hospital's clinical records. Another group's sensitive role joins by adding
 * its own question there.
 *
 * The secret and the recovery codes are encrypted on the user. A code is
 * good for one use (the step is remembered), a recovery code once. Passing it
 * is remembered for the session only, so every sign-in asks again
 * (EnsureTwoFactorPassed).
 */
final class TwoFactor
{
    public const RECOVERY_CODES = 8;

    public const SESSION_KEY = 'two_factor_passed';

    public static function requiredFor(?User $user): bool
    {
        if ($user === null || $user->is_super_admin || $user->shop === null) {
            return false;
        }

        return $user->shop->isHealth() && $user->hasAccessTo(ShopScreen::HealthClinical);
    }

    public static function isEnabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    public static function passed(User $user): bool
    {
        return (int) session(self::SESSION_KEY) === $user->id;
    }

    public static function markPassed(User $user): void
    {
        session([self::SESSION_KEY => $user->id]);
    }

    /** A new, unconfirmed secret for setting up an app; any earlier setup stops working. */
    public static function begin(User $user): string
    {
        $secret = Totp::newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();

        return $secret;
    }

    /**
     * The first code from the app confirms it.
     *
     * @return list<string>|null the recovery codes, shown once; null when the code is wrong
     */
    public static function confirm(User $user, string $code): ?array
    {
        if ($user->two_factor_secret === null || ! self::useCode($user, $code)) {
            return null;
        }

        $codes = array_map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)), range(1, self::RECOVERY_CODES));
        $user->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /** A code from the app, or one of the recovery codes (used up). */
    public static function verify(User $user, string $code): bool
    {
        if (! self::isEnabled($user)) {
            return false;
        }

        if (self::useCode($user, $code)) {
            return true;
        }

        $typed = Str::upper(trim($code));
        $codes = $user->two_factor_recovery_codes ?? [];
        $left = array_values(array_filter($codes, fn (string $saved) => ! hash_equals($saved, $typed)));

        if (count($left) === count($codes)) {
            return false;
        }

        $user->forceFill(['two_factor_recovery_codes' => $left])->save();

        return true;
    }

    /** Off for this user: they set it up again at their next sign-in if they still need it (the owner resets a lost phone). */
    public static function reset(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null])->save();
    }

    public static function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** A code matches and its time step hasn't been used before by this user. */
    private static function useCode(User $user, string $code): bool
    {
        $step = Totp::matchingStep((string) $user->two_factor_secret, $code);
        $key = 'two_factor_step.'.$user->id;

        if ($step === null || $step <= (int) Cache::get($key, 0)) {
            return false;
        }

        Cache::put($key, $step, now()->addMinutes(5));

        return true;
    }
}
