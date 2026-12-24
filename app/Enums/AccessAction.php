<?php

namespace App\Enums;

/** What someone did to a sensitive record (App\Support\AuditTrail). */
enum AccessAction: string
{
    case Viewed = 'viewed';
    case Created = 'created';
    case Updated = 'updated';
    /** Finalised: from now on a change is an amendment beside the original. */
    case Signed = 'signed';
    case Amended = 'amended';
    /** A chart entry marked "entered in error" with a reason: it stays, crossed out. */
    case StruckOut = 'struck_out';
    case Printed = 'printed';
    /** Sent or made available outside the app: a WhatsApp notice, the patient's link. */
    case Shared = 'shared';
    /** Opened by the person themselves on their own link, after the one-time code. */
    case OpenedOnline = 'opened_online';
    /** Who may see the records changed (an owner's clinical access switched). */
    case AccessChanged = 'access_changed';

    public function label(): string
    {
        return match ($this) {
            self::Viewed => 'Viewed',
            self::Created => 'Created',
            self::Updated => 'Changed',
            self::Signed => 'Signed',
            self::Amended => 'Amended',
            self::StruckOut => 'Struck out',
            self::Printed => 'Printed',
            self::Shared => 'Shared',
            self::OpenedOnline => 'Opened online',
            self::AccessChanged => 'Access changed',
        };
    }
}
