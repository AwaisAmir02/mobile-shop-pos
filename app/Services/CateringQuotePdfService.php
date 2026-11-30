<?php

namespace App\Services;

use App\Models\CateringEvent;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A catering quote (Food group P2): the event, each option with its dishes,
 * price per head and fixed extras, what it comes to at the expected
 * headcount, and the terms (billed on the final headcount, never below the
 * guaranteed one; the deposit kept if cancelled within the shop's cutoff).
 * Prices are before any tax, which the bill adds at the shop's own rates.
 */
class CateringQuotePdfService
{
    public function download(CateringEvent $event): StreamedResponse
    {
        $output = $this->render($event);

        return response()->streamDownload(fn () => print ($output), 'quote-'.$event->reference().'.pdf');
    }

    public function render(CateringEvent $event): string
    {
        $event->loadMissing(['options.items', 'customer']);

        return Pdf::loadView('pdf.catering-quote', [
            'event' => $event,
            'shop' => $event->shop,
            'forfeitDays' => (int) $event->shop->catering_forfeit_days,
        ])->setPaper('a4')->output();
    }
}
