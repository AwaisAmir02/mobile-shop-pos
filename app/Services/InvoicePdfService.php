<?php

namespace App\Services;

use App\Actions\TaxInvoices;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Fiscal\FiscalPrint;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoicePdfService
{
    public function download(Sale $sale): StreamedResponse
    {
        $output = $this->render($sale);

        return response()->streamDownload(
            fn () => print ($output),
            $sale->invoiceNumber().'.pdf'
        );
    }

    public function downloadCreditNote(SaleReturn $return): StreamedResponse
    {
        $return->loadMissing(['items', 'sale.shop', 'sale.customer', 'customer', 'user']);
        $output = Pdf::loadView('pdf.credit-note', ['return' => $return])->setPaper('a5')->output();

        return response()->streamDownload(fn () => print ($output), $return->number().'.pdf');
    }

    public function render(Sale $sale): string
    {
        return Pdf::loadView('pdf.invoice', $this->viewData($sale))->setPaper('a5')->output();
    }

    /** @return array{sale: Sale, taxLines: mixed, fiscal: ?array} */
    public function viewData(Sale $sale): array
    {
        $sale->loadMissing(['items.product:id,hs_code', 'shop', 'user', 'payments']);
        $taxed = (float) $sale->tax_amount > 0 && ! $sale->shop->isFood();

        return [
            'sale' => $sale,
            // A sales tax invoice shows each line's value excluding tax and its tax.
            'taxLines' => $taxed ? TaxInvoices::lines($sale) : null,
            // Reported to a tax authority: its number and QR code (and FBR's logo).
            'fiscal' => FiscalPrint::for($sale),
        ];
    }
}
