<?php

namespace App\Services;

use App\Models\Consignment;
use App\Models\Sale;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Every parcel behind a shipper's monthly invoice (App\Actions\ShipperInvoices). */
class ShipperStatementPdfService
{
    public function download(Sale $sale): StreamedResponse
    {
        $output = $this->render($sale);

        return response()->streamDownload(fn () => print ($output), $sale->invoiceNumber().'-parcels.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(Sale $sale): string
    {
        $parcels = fn () => Consignment::withoutGlobalScopes()->where('sale_id', $sale->id);
        $all = $parcels()->toBase()->selectRaw('COUNT(*) as parcels, SUM(charged_amount) as charges')->first();
        // Too many to list: added up by day, with each one in ParcelListCsvService.
        $long = $all->parcels > ParcelListCsvService::PDF_ROWS;

        return Pdf::loadView('pdf.shipper-statement', [
            'sale' => $sale, 'shop' => $sale->shop, 'shipper' => $sale->customer, 'count' => (int) $all->parcels, 'charges' => round((float) $all->charges, 2),
            'parcels' => $long ? collect() : $parcels()->orderBy('charged_on')->orderBy('id')->get(),
            'days' => $long ? $parcels()->toBase()->groupBy('charged_on')->orderBy('charged_on')->selectRaw('charged_on as day, COUNT(*) as parcels, SUM(charged_grams) as grams, SUM(charged_amount) as charges')->get() : collect(),
        ])->setPaper('a4')->output();
    }
}
