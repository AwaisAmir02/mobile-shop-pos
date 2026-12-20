<?php

namespace App\Services;

use App\Enums\ShopTerm;
use App\Exceptions\ExportTooLargeException;
use App\Exports\MultiTableExport;
use App\Exports\TableExport;
use App\Models\Shop;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one shared export mechanism behind every "Export" button in the app
 * (Sales History, Stock In History, Udhaar, Party Ledger, and any screen
 * added later) — each screen's own Livewire component is responsible only
 * for building its own headers/rows/column-types/filter summary from
 * whatever it currently has on screen; this service turns that into a
 * correctly formatted PDF or Excel file. Nothing screen-specific lives
 * here, so there is exactly one place that knows how to lay out a table
 * export, not four hand-rolled copies of the same concern.
 */
class TableExportService
{
    /**
     * Above this many rows, rendering a PDF (dompdf) or building an
     * in-memory spreadsheet (PhpSpreadsheet) synchronously inside a single
     * web request risks running long/heavy enough to tie up a PHP-FPM
     * worker and starve unrelated concurrent requests.
     */
    public const MAX_ROWS = 5000;

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string>>  $rows  Already display-formatted strings — a PDF is purely visual.
     */
    public function toPdf(
        string $title,
        Shop $shop,
        string $filtersSummary,
        array $headers,
        array $rows,
        string $orientation = 'landscape',
    ): StreamedResponse {
        $this->assertWithinLimit(count($rows));

        $pdf = Pdf::loadView('pdf.table-export', [
            'title' => $title,
            'shop' => $shop,
            'filtersSummary' => $filtersSummary,
            'generatedAt' => now(),
            'headers' => $this->headings($headers, $shop),
            'rows' => $rows,
        ])->setPaper('a4', $orientation);

        $filename = $this->filename($title, 'pdf');

        return response()->streamDownload(fn () => print ($pdf->output()), $filename);
    }

    /**
     * Column names in the shop's own words (Family for a school's Customer).
     *
     * @param  array<int, string>  $headers
     * @return array<int, string>
     */
    protected function headings(array $headers, Shop $shop): array
    {
        return array_map(fn (string $header) => ShopTerm::heading($header, $shop), $headers);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows  Real typed values — numbers as numbers, dates via
     *                                               TableExport::excelDate(), never pre-formatted strings.
     * @param  array<int, string>  $columnTypes  Same order as $headers: 'string'|'integer'|'currency'|'date'.
     */
    public function toExcel(
        string $title,
        Shop $shop,
        string $filtersSummary,
        array $headers,
        array $rows,
        array $columnTypes,
    ): BinaryFileResponse {
        $this->assertWithinLimit(count($rows));

        $filename = $this->filename($title, 'xlsx');

        return Excel::download(
            new TableExport($title, $shop->invoiceDisplayName(), $filtersSummary, $this->headings($headers, $shop), $rows, $columnTypes),
            $filename
        );
    }

    /**
     * For a screen with more than one logical table (e.g. the per-customer
     * Udhaar page: Ledger + Other Amounts Owed) — one PDF with a titled
     * section per table.
     *
     * @param  array<int, array{title: string, headers: array<int, string>, rows: array<int, array<int, string>>}>  $sections
     */
    public function toPdfSections(
        string $title,
        Shop $shop,
        string $filtersSummary,
        array $sections,
        string $orientation = 'landscape',
    ): StreamedResponse {
        $this->assertWithinLimit($this->totalSectionRows($sections));

        $pdf = Pdf::loadView('pdf.multi-table-export', [
            'title' => $title,
            'shop' => $shop,
            'filtersSummary' => $filtersSummary,
            'generatedAt' => now(),
            'sections' => $sections,
        ])->setPaper('a4', $orientation);

        $filename = $this->filename($title, 'pdf');

        return response()->streamDownload(fn () => print ($pdf->output()), $filename);
    }

    /**
     * @param  array<int, array{title: string, headers: array<int, string>, rows: array<int, array<int, mixed>>, columnTypes: array<int, string>}>  $sections
     */
    public function toExcelSections(
        string $title,
        Shop $shop,
        string $filtersSummary,
        array $sections,
    ): BinaryFileResponse {
        $this->assertWithinLimit($this->totalSectionRows($sections));

        $filename = $this->filename($title, 'xlsx');

        return Excel::download(
            new MultiTableExport($title, $shop->invoiceDisplayName(), $filtersSummary, $sections),
            $filename
        );
    }

    /**
     * Escapes a value that would otherwise be interpreted by Excel/Sheets
     * as a formula when the cell is opened (a leading =, +, -, or @) by
     * prefixing it with a single quote, which forces text interpretation
     * without changing what's visibly displayed.
     */
    public static function sanitizeCell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@]/', $value) === 1 ? "'".$value : $value;
    }

    protected function filename(string $title, string $extension): string
    {
        return Str::slug($title).'-'.now()->format('Y-m-d-His').'.'.$extension;
    }

    protected function assertWithinLimit(int $rowCount): void
    {
        if ($rowCount > self::MAX_ROWS) {
            throw ExportTooLargeException::forRowCount($rowCount, self::MAX_ROWS);
        }
    }

    /** @param  array<int, array{rows: array<int, mixed>}>  $sections */
    protected function totalSectionRows(array $sections): int
    {
        return array_sum(array_map(fn (array $section) => count($section['rows']), $sections));
    }
}
