<?php

namespace App\Enums;

/** Where a shop or a buyer is: it decides which authority collects sales tax on services. */
enum Province: string
{
    case Punjab = 'punjab';
    case Sindh = 'sindh';
    case KhyberPakhtunkhwa = 'kp';
    case Balochistan = 'balochistan';
    case Islamabad = 'islamabad';
    case Ajk = 'ajk';
    case GilgitBaltistan = 'gb';

    public function label(): string
    {
        return match ($this) {
            self::Punjab => 'Punjab',
            self::Sindh => 'Sindh',
            self::KhyberPakhtunkhwa => 'Khyber Pakhtunkhwa',
            self::Balochistan => 'Balochistan',
            self::Islamabad => 'Islamabad Capital Territory',
            self::Ajk => 'Azad Jammu & Kashmir',
            self::GilgitBaltistan => 'Gilgit-Baltistan',
        };
    }

    /** Who collects sales tax on services here; goods are always FBR's. Null where it is outside these four. */
    public function servicesAuthority(): ?TaxAuthority
    {
        return match ($this) {
            self::Punjab => TaxAuthority::Pra,
            self::Sindh => TaxAuthority::Srb,
            self::KhyberPakhtunkhwa => TaxAuthority::Kpra,
            self::Balochistan => TaxAuthority::Bra,
            self::Islamabad => TaxAuthority::Fbr,
            self::Ajk, self::GilgitBaltistan => null,
        };
    }
}
