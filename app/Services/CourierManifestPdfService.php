<?php

namespace App\Services;

use App\Models\CourierBagItem;
use App\Models\CourierManifest;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The paper that rides with a trip between branches: every bag and loose parcel, for the other end to tick off. */
class CourierManifestPdfService
{
    public function download(CourierManifest $manifest): StreamedResponse
    {
        $output = $this->render($manifest);

        return response()->streamDownload(fn () => print ($output), $manifest->number().'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(CourierManifest $manifest): string
    {
        $items = $manifest->items()->withoutGlobalScopes()->with(['bag.toBranch', 'consignment'])->get();

        return Pdf::loadView('pdf.courier-manifest', [
            'manifest' => $manifest, 'items' => $items, 'shop' => $manifest->shop,
            'inBags' => CourierBagItem::withoutGlobalScopes()->whereIn('courier_bag_id', $items->pluck('courier_bag_id')->filter())->selectRaw('courier_bag_id, count(*) as total')->groupBy('courier_bag_id')->toBase()->pluck('total', 'courier_bag_id'),
        ])->setPaper('a4')->output();
    }
}
