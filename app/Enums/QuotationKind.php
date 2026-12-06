<?php

namespace App\Enums;

/** What the document is called: a quotation, or a proforma invoice (sent ahead of payment or shipment). Nothing else differs. */
enum QuotationKind: string
{
    case Quotation = 'quotation';
    case Proforma = 'proforma';

    public function label(): string
    {
        return match ($this) {
            self::Quotation => 'Quotation',
            self::Proforma => 'Proforma invoice',
        };
    }

    /** QT-0007 or PI-0007. */
    public function prefix(): string
    {
        return $this === self::Proforma ? 'PI' : 'QT';
    }
}
