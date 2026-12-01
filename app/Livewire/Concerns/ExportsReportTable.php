<?php

namespace App\Livewire\Concerns;

use App\Services\TableExportService;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PDF and Excel export for a report screen with one table, for reports whose
 * ReportQueries class has filtersSummary(), tableHeaders(), tableRows() and
 * columnTypes() (the ScreenReport shape). The screen gives report() and
 * reportTitle(). Uses GuardsExportSize and Toasts, which the screen also uses.
 */
trait ExportsReportTable
{
    abstract protected function report(): object;

    abstract protected function reportTitle(): string;

    public function exportPdf(TableExportService $exportService): ?StreamedResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toPdf($this->reportTitle(), Auth::user()->shop->name, $report->filtersSummary(), $report->tableHeaders(), $report->tableRows(forExcel: false)));
    }

    public function exportExcel(TableExportService $exportService): ?BinaryFileResponse
    {
        $report = $this->report();

        return $this->guardExportSize(fn () => $exportService->toExcel($this->reportTitle(), Auth::user()->shop->name, $report->filtersSummary(), $report->tableHeaders(), $report->tableRows(forExcel: true), $report->columnTypes()));
    }
}
