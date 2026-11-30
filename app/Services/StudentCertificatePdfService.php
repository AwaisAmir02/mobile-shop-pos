<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\StudentCertificate;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A leaving or character certificate (Education group P2), from what it
 * said when it was issued (StudentCertificate::details), so a reprint
 * matches the original.
 */
class StudentCertificatePdfService
{
    public function download(StudentCertificate $certificate): StreamedResponse
    {
        $output = $this->render($certificate);

        return response()->streamDownload(fn () => print ($output), $certificate->number.'.pdf');
    }

    public function render(StudentCertificate $certificate): string
    {
        return Pdf::loadView('pdf.student-certificate', [
            'shop' => Shop::findOrFail($certificate->shop_id),
            'certificate' => $certificate,
            'd' => $certificate->details ?? [],
        ])->setPaper('a4')->output();
    }
}
