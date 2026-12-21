<?php

namespace App\Services;

use App\Models\ShipperPayout;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** What a shipper gets with their payout: every parcel's COD, the tax withheld on it and its charge, down to what they were paid. */
class ShipperPayoutPdfService
{
    public function download(ShipperPayout $payout): StreamedResponse
    {
        $output = $this->render($payout);

        return response()->streamDownload(fn () => print ($output), $payout->number().'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(ShipperPayout $payout): string
    {
        $items = fn () => $payout->items()->withoutGlobalScopes();
        // Too many to list: added up by the day they were done, with each one in ParcelListCsvService.
        $long = $items()->count() > ParcelListCsvService::PDF_ROWS;
        $day = 'DATE(DATE_ADD(COALESCE(consignments.delivered_at, consignments.returned_at), INTERVAL 5 HOUR))';

        return Pdf::loadView('pdf.shipper-payout', [
            'payout' => $payout, 'shop' => $payout->shop, 'items' => $long ? collect() : $items()->with('consignment')->get(), 'codCount' => $items()->where('cod_amount', '>', 0)->count(),
            'days' => $long ? $items()->reorder()->toBase()->join('consignments', 'consignments.id', '=', 'shipper_payout_items.consignment_id')->groupByRaw($day)->orderByRaw($day)
                ->selectRaw("{$day} as day, COUNT(*) as parcels, SUM(shipper_payout_items.cod_amount) as cod, SUM(shipper_payout_items.tax_withheld) as tax, SUM(shipper_payout_items.charge) as charge")->get() : collect(),
        ])->setPaper('a4')->output();
    }
}
