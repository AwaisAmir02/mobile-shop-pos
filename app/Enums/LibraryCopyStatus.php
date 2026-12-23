<?php

namespace App\Enums;

/** One physical copy of a library book: on the shelf, out on loan, lost, or taken out of the library (worn out, given away). */
enum LibraryCopyStatus: string
{
    case Available = 'available';
    case Issued = 'issued';
    case Lost = 'lost';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'On the shelf',
            self::Issued => 'Issued',
            self::Lost => 'Lost',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /** Still part of the library's stock: counted in its copies. */
    public function inStock(): bool
    {
        return $this === self::Available || $this === self::Issued;
    }
}
