<?php

namespace App\Services;

use App\Actions\Quotations;
use App\Models\Quotation;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A quotation or proforma invoice (Company group P1): the shop with its NTN
 * and STRN, the customer with theirs, each line, the discount, the sales
 * tax at the shop's own rates today, the total, the valid-until date and
 * the shop's terms.
 */
class QuotationPdfService
{
    public function download(Quotation $quotation): StreamedResponse
    {
        $output = $this->render($quotation);

        return response()->streamDownload(fn () => print ($output), $quotation->reference().'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(Quotation $quotation): string
    {
        $quotation->loadMissing(['lines', 'customer', 'shop']);

        return Pdf::loadView('pdf.quotation', [
            'quotation' => $quotation,
            'shop' => $quotation->shop,
            'totals' => Quotations::totals($quotation),
        ])->setPaper('a4')->output();
    }
}
