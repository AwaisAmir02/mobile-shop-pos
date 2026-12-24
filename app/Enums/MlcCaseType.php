<?php

namespace App\Enums;

/** The kinds of case the law wants on the medico-legal register. */
enum MlcCaseType: string
{
    case RoadAccident = 'road_accident';
    case Assault = 'assault';
    case Firearm = 'firearm';
    case Burn = 'burn';
    case Poisoning = 'poisoning';
    case SexualAssault = 'sexual_assault';
    case AttemptedSuicide = 'attempted_suicide';
    case WorkInjury = 'work_injury';
    case AnimalBite = 'animal_bite';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::RoadAccident => 'Road accident',
            self::Assault => 'Assault / fight',
            self::Firearm => 'Firearm injury',
            self::Burn => 'Burns',
            self::Poisoning => 'Poisoning',
            self::SexualAssault => 'Sexual assault',
            self::AttemptedSuicide => 'Attempted suicide',
            self::WorkInjury => 'Injury at work',
            self::AnimalBite => 'Animal bite',
            self::Other => 'Other',
        };
    }
}
