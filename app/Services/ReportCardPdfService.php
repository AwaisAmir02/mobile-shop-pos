<?php

namespace App\Services;

use App\Actions\Exams;
use App\Models\Exam;
use App\Models\Shop;
use App\Models\Student;
use App\ReportQueries\ExamResults;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Report cards (Education group P2): one A4 page per student, the parent's
 * copy above the school's, the fee voucher's layout. Each shows the exam's
 * papers with marks, pass marks and grades, the total, percentage, grade,
 * pass or fail and position in the section (ExamResults).
 */
class ReportCardPdfService
{
    /** Bulk printing is capped so a page request stays quick; print a section at a time. */
    public const MAX_PER_FILE = 200;

    public function download(Exam $exam, Student $student): StreamedResponse
    {
        $output = $this->render($exam, $student);

        return response()->streamDownload(fn () => print ($output), 'report-card-'.$student->admission_no.'.pdf');
    }

    /** @param  Collection<int, Student>  $students */
    public function downloadMany(Exam $exam, Collection $students, string $name): StreamedResponse
    {
        $output = $this->renderMany($exam, $students);

        return response()->streamDownload(fn () => print ($output), $name.'.pdf');
    }

    public function render(Exam $exam, Student $student): string
    {
        return $this->renderMany($exam, collect([$student]));
    }

    /** @param  Collection<int, Student>  $students */
    public function renderMany(Exam $exam, Collection $students): string
    {
        $shop = Shop::findOrFail($exam->shop_id);
        $results = new ExamResults($exam);

        return Pdf::loadView('pdf.report-card', [
            'shop' => $shop,
            'exam' => $exam,
            'pages' => $students->take(self::MAX_PER_FILE)->map(function (Student $student) use ($results) {
                $result = $results->forStudent($student);

                return $result + ['positionLabel' => Exams::positionLabel($result)];
            })->values()->all(),
        ])->setPaper('a4')->output();
    }
}
