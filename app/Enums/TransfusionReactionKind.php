<?php

namespace App\Enums;

/** The kinds of transfusion reaction a hospital reports (haemovigilance). */
enum TransfusionReactionKind: string
{
    case Febrile = 'febrile';
    case Allergic = 'allergic';
    case Anaphylaxis = 'anaphylaxis';
    case AcuteHaemolytic = 'acute_haemolytic';
    case DelayedHaemolytic = 'delayed_haemolytic';
    case Overload = 'taco';
    case LungInjury = 'trali';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Febrile => 'Febrile (fever, chills)',
            self::Allergic => 'Allergic (rash, itching)',
            self::Anaphylaxis => 'Anaphylaxis',
            self::AcuteHaemolytic => 'Acute haemolytic',
            self::DelayedHaemolytic => 'Delayed haemolytic',
            self::Overload => 'Circulatory overload (TACO)',
            self::LungInjury => 'Lung injury (TRALI)',
            self::Other => 'Other',
        };
    }
}
