<?php

namespace App\Enums;

/** Where an enquiry stands (App\Actions\Enquiries): still being followed up, won (it became the business's first document), or lost with a reason. */
enum EnquiryStatus: string
{
    case Open = 'open';
    case Won = 'won';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Won => 'Won',
            self::Lost => 'Lost',
        };
    }
}
