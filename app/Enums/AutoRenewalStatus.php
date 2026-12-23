<?php

namespace App\Enums;

/**
 * A member's automatic renewal through Safepay (App\Actions\AutoRenewals).
 * Only Active and Failing stop the manual renewal reminder: Safepay is
 * still charging or retrying. Stopped hands the member back to it.
 */
enum AutoRenewalStatus: string
{
    // Link made, the member hasn't approved it in Safepay yet.
    case Pending = 'pending';
    case Active = 'active';
    // The last charge failed; Safepay retries on its own.
    case Failing = 'failing';
    // Cancelled, ended, paused or unpaid at Safepay, or switched off here.
    case Stopped = 'stopped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for the member',
            self::Active => 'Auto-renewing',
            self::Failing => 'Last charge failed',
            self::Stopped => 'Stopped',
        };
    }

    public function charging(): bool
    {
        return $this === self::Active || $this === self::Failing;
    }

    /** @return list<string> */
    public static function chargingValues(): array
    {
        return [self::Active->value, self::Failing->value];
    }
}
