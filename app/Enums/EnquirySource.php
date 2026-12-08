<?php

namespace App\Enums;

/** How an enquiry reached the business: kept short so a source report stays readable. */
enum EnquirySource: string
{
    case WalkIn = 'walk_in';
    case Phone = 'phone';
    case WhatsApp = 'whatsapp';
    case Social = 'social';
    case Website = 'website';
    case Referral = 'referral';
    /** A salesman or booker called on them (a distributor's new shop on the beat, a factory's dealer). */
    case Visit = 'visit';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::WalkIn => 'Walk-in',
            self::Phone => 'Phone call',
            self::WhatsApp => 'WhatsApp',
            self::Social => 'Facebook / Instagram',
            self::Website => 'Website',
            self::Referral => 'Referred by someone',
            self::Visit => 'Our visit',
            self::Other => 'Other',
        };
    }
}
