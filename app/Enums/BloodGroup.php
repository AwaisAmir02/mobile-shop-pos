<?php

namespace App\Enums;

/**
 * An ABO and Rh(D) blood group, and which donor groups a patient can take:
 * red cells need the donor's ABO antigens to be ones the patient has (O to
 * anyone), and an Rh-negative patient takes Rh-negative red cells; plasma
 * (FFP, cryo, platelets) the other way round on ABO, with Rh not counted.
 */
enum BloodGroup: string
{
    case APos = 'a_pos';
    case ANeg = 'a_neg';
    case BPos = 'b_pos';
    case BNeg = 'b_neg';
    case AbPos = 'ab_pos';
    case AbNeg = 'ab_neg';
    case OPos = 'o_pos';
    case ONeg = 'o_neg';

    public function label(): string
    {
        return $this->abo().($this->rhPositive() ? '+' : '-');
    }

    public function abo(): string
    {
        return match ($this) {
            self::APos, self::ANeg => 'A',
            self::BPos, self::BNeg => 'B',
            self::AbPos, self::AbNeg => 'AB',
            self::OPos, self::ONeg => 'O',
        };
    }

    public function rhPositive(): bool
    {
        return in_array($this, [self::APos, self::BPos, self::AbPos, self::OPos], true);
    }

    /** Whether this donor's unit of $component suits a patient of group $patient. */
    public function suits(self $patient, BloodComponent $component): bool
    {
        if ($component->isRedCells()) {
            $abo = str_split(str_replace('O', '', $this->abo()));

            return array_diff(array_filter($abo), str_split($patient->abo())) === [] && ($patient->rhPositive() || ! $this->rhPositive());
        }

        $antigens = array_filter(str_split(str_replace('O', '', $patient->abo())));

        return array_diff($antigens, str_split(str_replace('O', '', $this->abo()))) === [];
    }
}
