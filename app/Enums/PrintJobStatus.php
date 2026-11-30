<?php

namespace App\Enums;

/** A print job: waiting for the agent, taken by it, printed, or failed (after its tries). */
enum PrintJobStatus: string
{
    case Queued = 'queued';
    case Claimed = 'claimed';
    case Printed = 'printed';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Waiting',
            self::Claimed => 'Printing',
            self::Printed => 'Printed',
            self::Failed => 'Failed',
        };
    }
}
