<?php

namespace App\Services;

use App\Enums\FranchiseEntryType;
use App\Models\Franchise;
use App\Models\FranchiseEntry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A franchise's account for a period: what it brought forward, every share and payment, and what is owed at the end. */
class FranchiseStatementPdfService
{
    /** @return HasMany<FranchiseEntry, Franchise> what counts in the period */
    public static function entries(Franchise $franchise, string $from, string $to): HasMany
    {
        return $franchise->entries()->whereNull('cancelled_at')->where('entry_date', '>=', $from)->where('entry_date', '<=', $to);
    }

    /**
     * A busy franchise earns on thousands of parcels a month: past the
     * list's limit, its shares are added up by day, and each payment and
     * correction still has its own line.
     *
     * @return array{opening: float, entries: Collection<int, FranchiseEntry>, days: Collection<int, object>, count: int, closing: float, totals: Collection<string, float>}
     */
    public static function figures(Franchise $franchise, string $from, string $to): array
    {
        $opening = round((float) $franchise->entries()->whereNull('cancelled_at')->where('entry_date', '<', $from)->sum('amount'), 2);
        $totals = self::entries($franchise, $from, $to)->reorder()->toBase()->groupBy('type')->selectRaw('type, SUM(amount) as amount, COUNT(*) as entries')->get()->keyBy('type');
        $long = $totals->sum('entries') > ParcelListCsvService::PDF_ROWS;
        $shares = array_map(fn (FranchiseEntryType $type) => $type->value, array_filter(FranchiseEntryType::cases(), fn (FranchiseEntryType $type) => $type->isShare()));

        return [
            'opening' => $opening, 'closing' => round($opening + (float) $totals->sum('amount'), 2), 'count' => (int) $totals->sum('entries'),
            'entries' => self::entries($franchise, $from, $to)->when($long, fn ($q) => $q->whereNotIn('type', $shares))->with('consignment')->orderBy('entry_date')->orderBy('id')->get(),
            'days' => $long ? self::entries($franchise, $from, $to)->reorder()->toBase()->whereIn('type', $shares)->groupBy('entry_date', 'type')->orderBy('entry_date')->orderBy('type')->selectRaw('entry_date, type, COUNT(*) as parcels, SUM(base_amount) as base, SUM(amount) as amount')->get() : collect(),
            'totals' => $totals->map(fn ($row) => round((float) $row->amount, 2)),
        ];
    }

    public function render(Franchise $franchise, string $from, string $to): string
    {
        return Pdf::loadView('pdf.franchise-statement', ['franchise' => $franchise->loadMissing('branch'), 'shop' => $franchise->shop, 'from' => $from, 'to' => $to] + self::figures($franchise, $from, $to))->output();
    }

    public function download(Franchise $franchise, string $from, string $to): StreamedResponse
    {
        $pdf = $this->render($franchise, $from, $to);

        return response()->streamDownload(fn () => print ($pdf), 'franchise-'.\Illuminate\Support\Str::slug($franchise->branch->name).'-'.$from.'-to-'.$to.'.pdf');
    }
}
