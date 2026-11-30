<?php

namespace App\Services;

use App\Actions\GuestOrders;
use App\Models\DiningTable;
use App\Services\Marketing\QrCodeService;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** One QR poster per table (Food group P2): scan to order from this table (GuestOrders). */
class TableQrPdfService
{
    public function __construct(protected QrCodeService $qr) {}

    public function download(DiningTable $table): StreamedResponse
    {
        $output = $this->render($table);

        return response()->streamDownload(fn () => print ($output), 'table-'.\Illuminate\Support\Str::slug($table->name).'-qr.pdf');
    }

    public function render(DiningTable $table): string
    {
        $shop = $table->shop;

        return Pdf::loadView('pdf.table-qr', [
            'shop' => $shop,
            'table' => $table,
            'qrImage' => $this->qr->dataUri(route('table-order.show', GuestOrders::tokenFor($table)), 14),
        ])->setPaper('a5')->output();
    }
}
