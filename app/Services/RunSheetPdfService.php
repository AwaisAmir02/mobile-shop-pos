<?php

namespace App\Services;

use App\Models\RunSheet;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A rider's run sheet on paper: every stop with its cash, and room for the receiver's signature. */
class RunSheetPdfService
{
    public function download(RunSheet $sheet): StreamedResponse
    {
        $output = $this->render($sheet);

        return response()->streamDownload(fn () => print ($output), $sheet->number().'.pdf', ['Content-Type' => 'application/pdf']);
    }

    public function render(RunSheet $sheet): string
    {
        return Pdf::loadView('pdf.run-sheet', ['sheet' => $sheet, 'items' => $sheet->items()->withoutGlobalScopes()->with('consignment')->get(), 'shop' => $sheet->shop])->setPaper('a4')->output();
    }
}
