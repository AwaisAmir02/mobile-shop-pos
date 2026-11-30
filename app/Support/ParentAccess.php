<?php

namespace App\Support;

use App\Enums\OtpChannel;
use App\Enums\OtpPurpose;
use App\Models\Customer;
use App\Services\Auth\VerificationCodes;
use RuntimeException;

/**
 * The second step on a parent's link (/k/…): the fees on it are open to
 * anyone holding the link, like any customer's ledger, but a child's
 * attendance (and in P2, results) is shown only after a code sent to the
 * phone the school has on file for the family. Never a phone typed in on the
 * page, so a forwarded link alone can't open it.
 *
 * Reuses the app's own one-time codes (VerificationCodes: WhatsApp, then
 * SMS), with their rate limits. Opening lasts MINUTES in that browser.
 */
class ParentAccess
{
    public const MINUTES = 30;

    public static function granted(Customer $family): bool
    {
        return (int) session(self::key($family), 0) > now()->getTimestamp();
    }

    /** Whether a code can be sent at all: the family has a valid phone, and the app has a phone channel set up. */
    public static function available(Customer $family): bool
    {
        return self::destination($family) !== null && app(VerificationCodes::class)->phoneChannelsAvailable();
    }

    /** Sends a code to the family's phone on file; throws with a message to show. */
    public static function sendCode(Customer $family, ?string $ip): OtpChannel
    {
        $destination = self::destination($family) ?? throw new RuntimeException('The school has no mobile number for you. Please ask the school.');

        return app(VerificationCodes::class)->send(OtpPurpose::ParentAccess, OtpChannel::WhatsApp, $destination, $ip);
    }

    public static function verify(Customer $family, string $code): bool
    {
        $destination = self::destination($family);

        if ($destination === null || ! app(VerificationCodes::class)->verify(OtpPurpose::ParentAccess, $destination, $code)) {
            return false;
        }

        session([self::key($family) => now()->addMinutes(self::MINUTES)->getTimestamp()]);

        return true;
    }

    /** "+92 300 ••••567", for "we sent a code to…". */
    public static function maskedPhone(Customer $family): ?string
    {
        $destination = self::destination($family);

        return $destination === null ? null : preg_replace('/^(\+92 \d{3}) \d{4}(\d{3})$/', '$1 ••••$2', PhoneNumber::display($destination));
    }

    protected static function destination(Customer $family): ?string
    {
        return PhoneNumber::normalize($family->phone);
    }

    protected static function key(Customer $family): string
    {
        return 'parent_access.'.$family->id;
    }
}
