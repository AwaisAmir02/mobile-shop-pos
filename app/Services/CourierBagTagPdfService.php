<?php

namespace App\Services;

use App\Models\CourierBag;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The tag tied to a bag: its number as a barcode and where it is going, on the same 4 × 6 inch sticker as a parcel. */
class CourierBagTagPdfService
{
    public function download(CourierBag $bag): StreamedResponse
    {
        $output = $this->render($bag);

        return response()->streamDownload(fn () => print ($output), $bag->number.'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(CourierBag $bag): string
    {
        return Pdf::loadView('pdf.courier-bag-tag', ['bag' => $bag, 'shop' => $bag->shop, 'count' => $bag->items()->withoutGlobalScopes()->count(), 'barcode' => BarcodeService::imageDataUri($bag->number)])->setPaper([0, 0, 288, 432])->output();
    }
}
