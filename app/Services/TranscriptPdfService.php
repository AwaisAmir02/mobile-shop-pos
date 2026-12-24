<?php

namespace App\Services;

use App\Models\Shop;
use App\Models\Student;
use App\ReportQueries\AcademicRecord;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A semester student's transcript: every published semester's courses with
 * credit hours, grades and points, each semester's GPA and the CGPA so far,
 * a repeated course's other attempt marked as not counted (AcademicRecord).
 * On the school's letterhead like its certificates.
 */
class TranscriptPdfService
{
    public function download(Student $student): StreamedResponse
    {
        $output = $this->render($student);

        return response()->streamDownload(fn () => print ($output), 'transcript-'.$student->admission_no.'.pdf');
    }

    public function render(Student $student): string
    {
        return Pdf::loadView('pdf.transcript', $this->viewData($student))->setPaper('a4')->output();
    }

    /** @return array<string, mixed> */
    public function viewData(Student $student): array
    {
        $student->loadMissing('section.schoolClass');

        return [
            'shop' => Shop::findOrFail($student->shop_id),
            'student' => $student,
            'record' => AcademicRecord::forStudent($student),
            'printedOn' => now('Asia/Karachi'),
        ];
    }
}
