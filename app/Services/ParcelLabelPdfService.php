<?php

namespace App\Services;

use App\Models\Consignment;
use App\Models\Shop;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The label stuck on a parcel: one per 4 × 6 inch thermal sticker, or four to an A4 page. */
class ParcelLabelPdfService
{
    public const LAYOUT_STICKER = 'sticker';

    public const LAYOUT_A4 = 'a4';

    /** More than this at once takes too long to draw. */
    public const MAX = 200;

    /** @param  Collection<int, Consignment>  $parcels */
    public function output(Shop $shop, Collection $parcels, string $layout): string
    {
        return Pdf::loadView('pdf.parcel-label', [
            'shop' => $shop,
            'layout' => $layout,
            'labels' => $parcels->take(self::MAX)->map(fn (Consignment $parcel) => ['parcel' => $parcel, 'barcode' => BarcodeService::imageDataUri($parcel->tracking_number)])->values(),
        ])->setPaper($layout === self::LAYOUT_STICKER ? [0, 0, 288, 432] : 'a4')->output();
    }

    /** @param  Collection<int, Consignment>  $parcels */
    public function download(Shop $shop, Collection $parcels, string $layout): StreamedResponse
    {
        $pdf = $this->output($shop, $parcels, $layout);

        return response()->streamDownload(
            fn () => print ($pdf),
            $parcels->count() === 1 ? 'label-'.$parcels->first()->tracking_number.'.pdf' : 'parcel-labels-'.now()->format('Ymd-His').'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}
