<?php

namespace App\Enums;

/** How often a prescribed medicine is taken, as a doctor writes it, with the words printed for the patient. */
enum MedicineFrequency: string
{
    case Once = 'od';
    case Twice = 'bd';
    case Thrice = 'tds';
    case FourTimes = 'qid';
    case Bedtime = 'hs';
    case WhenNeeded = 'sos';
    case Now = 'stat';
    case Weekly = 'weekly';

    /** The doctor's shorthand. */
    public function label(): string
    {
        return match ($this) {
            self::Once => 'OD',
            self::Twice => 'BD',
            self::Thrice => 'TDS',
            self::FourTimes => 'QID',
            self::Bedtime => 'HS',
            self::WhenNeeded => 'SOS',
            self::Now => 'Stat',
            self::Weekly => 'Weekly',
        };
    }

    public function english(): string
    {
        return match ($this) {
            self::Once => 'Once a day',
            self::Twice => 'Twice a day',
            self::Thrice => 'Three times a day',
            self::FourTimes => 'Four times a day',
            self::Bedtime => 'At bedtime',
            self::WhenNeeded => 'When needed',
            self::Now => 'At once',
            self::Weekly => 'Once a week',
        };
    }

    /** Roman Urdu, as the rest of the app writes Urdu (the PDF engine can't join Urdu script). */
    public function urdu(): string
    {
        return match ($this) {
            self::Once => 'Din mein ek baar',
            self::Twice => 'Din mein do baar',
            self::Thrice => 'Din mein teen baar',
            self::FourTimes => 'Din mein chaar baar',
            self::Bedtime => 'Sotay waqt',
            self::WhenNeeded => 'Zaroorat ke waqt',
            self::Now => 'Foran',
            self::Weekly => 'Haftay mein ek baar',
        };
    }

    /** Doses a day, to work out how many to give for a number of days; null when it can't be counted. */
    public function perDay(): ?float
    {
        return match ($this) {
            self::Once, self::Bedtime => 1.0,
            self::Twice => 2.0,
            self::Thrice => 3.0,
            self::FourTimes => 4.0,
            self::Weekly => 1 / 7,
            self::WhenNeeded, self::Now => null,
        };
    }
}
