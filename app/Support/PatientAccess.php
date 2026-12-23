<?php

namespace App\Support;

use App\Enums\OtpChannel;
use App\Enums\OtpPurpose;
use App\Models\Patient;
use App\Services\Auth\VerificationCodes;
use RuntimeException;

/**
 * The second step on a payer's link (/k/…) before a patient's prescriptions
 * and reports open: a one-time code. ParentAccess's pattern, with the one
 * difference that matters: an adult's code goes to the adult's own phone,
 * never the payer's, so a family member who pays the bills can't open their
 * records. A minor's goes to the payer (the guardian). An adult who is their
 * own payer gets it on that phone. An adult with no phone of their own can't
 * open them online at all: they ask the clinic.
 *
 * Never a phone typed on the page. Opening lasts MINUTES in that browser.
 */
class PatientAccess
{
    public const MINUTES = 15;

    public static function granted(Patient $patient): bool
    {
        return (int) session(self::key($patient), 0) > now()->getTimestamp();
    }

    public static function available(Patient $patient): bool
    {
        return self::destination($patient) !== null && app(VerificationCodes::class)->phoneChannelsAvailable();
    }

    /** Sends the code to the patient's phone (a minor's: the guardian's); throws with a message to show. */
    public static function sendCode(Patient $patient, ?string $ip): OtpChannel
    {
        $destination = self::destination($patient) ?? throw new RuntimeException('There is no mobile number of your own on file. Please ask the clinic.');

        return app(VerificationCodes::class)->send(OtpPurpose::PatientAccess, OtpChannel::WhatsApp, $destination, $ip);
    }

    public static function verify(Patient $patient, string $code): bool
    {
        $destination = self::destination($patient);

        if ($destination === null || ! app(VerificationCodes::class)->verify(OtpPurpose::PatientAccess, $destination, $code)) {
            return false;
        }

        session([self::key($patient) => now()->addMinutes(self::MINUTES)->getTimestamp()]);

        return true;
    }

    public static function maskedPhone(Patient $patient): ?string
    {
        $destination = self::destination($patient);

        return $destination === null ? null : preg_replace('/^(\+92 \d{3}) \d{4}(\d{3})$/', '$1 ••••$2', PhoneNumber::display($destination));
    }

    /** Where the code goes: the guardian for a minor, the patient's own phone for an adult, the payer's only when it is theirs. */
    public static function destination(Patient $patient): ?string
    {
        if ($patient->isMinor()) {
            return PhoneNumber::normalize($patient->payer?->phone);
        }

        $own = PhoneNumber::normalize($patient->phone);

        if ($own !== null) {
            return $own;
        }

        return $patient->relation === Patient::SELF ? PhoneNumber::normalize($patient->payer?->phone) : null;
    }

    protected static function key(Patient $patient): string
    {
        return 'patient_access.'.$patient->id;
    }
}
