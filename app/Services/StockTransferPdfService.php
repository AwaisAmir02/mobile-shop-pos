<?php

namespace App\Services;

use App\Models\StockTransfer;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The delivery note that travels with a sent stock transfer, signed at both branches (Round B, B2). */
class StockTransferPdfService
{
    public function download(StockTransfer $transfer): StreamedResponse
    {
        $output = $this->render($transfer);

        return response()->streamDownload(fn () => print ($output), 'Transfer-'.$transfer->reference().'.pdf');
    }

    public function render(StockTransfer $transfer): string
    {
        $transfer = StockTransfer::withoutGlobalScopes()->with(['lines.slices.batch', 'fromBranch', 'toBranch', 'sender', 'receiver'])->findOrFail($transfer->id);
        $shop = \App\Models\Shop::findOrFail($transfer->shop_id);

        return Pdf::loadView('pdf.stock-transfer', ['transfer' => $transfer, 'shop' => $shop])->setPaper('a5')->output();
    }
}
