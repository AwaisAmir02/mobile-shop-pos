<?php

namespace App\Enums;

/** A certificate the school issues to a student (App\Actions\StudentCertificates). */
enum CertificateKind: string
{
    /** School leaving certificate: only for a student marked Left. */
    case Leaving = 'leaving';
    /** Character certificate: the school's own conduct text. */
    case Character = 'character';

    public function label(): string
    {
        return match ($this) {
            self::Leaving => 'Leaving certificate',
            self::Character => 'Character certificate',
        };
    }

    /** The serial number's prefix: LC-0001, CC-0001. */
    public function prefix(): string
    {
        return match ($this) {
            self::Leaving => 'LC',
            self::Character => 'CC',
        };
    }
}
