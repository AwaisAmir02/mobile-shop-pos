<?php

namespace App\Enums;

/** What a sales order's proof of delivery can hold besides the receiver's name (App\Actions\DeliveryProofs). */
enum DeliveryProofKind: string
{
    case Photo = 'photo';
    case Signature = 'signature';

    public function label(): string
    {
        return match ($this) {
            self::Photo => 'Photo',
            self::Signature => 'Signature',
        };
    }

    /** The sales_orders column its file path is kept in. */
    public function column(): string
    {
        return match ($this) {
            self::Photo => 'proof_photo_path',
            self::Signature => 'proof_signature_path',
        };
    }
}
