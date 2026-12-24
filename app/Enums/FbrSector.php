<?php

namespace App\Enums;

/** The sector in a registered person's FBR sales tax profile. */
enum FbrSector: string
{
    case AllOther = 'all_other';
    case Steel = 'steel';
    case Fmcg = 'fmcg';
    case Textile = 'textile';
    case Telecom = 'telecom';
    case Petroleum = 'petroleum';
    case Electricity = 'electricity';
    case Gas = 'gas';
    case Services = 'services';
    case Automobile = 'automobile';
    case CngStations = 'cng_stations';
    case Pharmaceuticals = 'pharmaceuticals';
    case WholesaleRetail = 'wholesale_retail';

    public function label(): string
    {
        return match ($this) {
            self::AllOther => 'All other sectors',
            self::Fmcg => 'FMCG',
            self::Electricity => 'Electricity distribution',
            self::Gas => 'Gas distribution',
            self::CngStations => 'CNG stations',
            self::WholesaleRetail => 'Wholesale / retail',
            default => ucfirst($this->value),
        };
    }
}
