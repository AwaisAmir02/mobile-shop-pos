<?php

namespace App\Enums;

/** A library loan (App\Actions\LibraryLoans): out with the student, back on the shelf, or lost and charged. */
enum LibraryLoanStatus: string
{
    case Issued = 'issued';
    case Returned = 'returned';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Issued => 'Issued',
            self::Returned => 'Returned',
            self::Lost => 'Lost',
        };
    }
}
