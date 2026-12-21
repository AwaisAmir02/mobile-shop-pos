<?php

namespace App\Services;

use App\Models\Consignment;
use App\Models\Franchise;
use App\Models\FranchiseEntry;
use App\Models\Sale;
use App\Models\ShipperPayout;
use App\Models\ShipperPayoutItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The parcels behind a payout, an invoice or a franchise's account, one per
 * line (Courier Network N4). A big shipper's week is thousands of parcels:
 * more than a PDF can hold, so past PDF_ROWS the statement adds them up by
 * day and this file has each one. Written a piece at a time, so its length
 * doesn't matter.
 */
class ParcelListCsvService
{
    /** The most parcels a statement lists one by one, and a screen shows at once. */
    public const PDF_ROWS = 500;

    public function payout(ShipperPayout $payout): StreamedResponse
    {
        return $this->stream($payout->number(), ['Parcel', 'Your Order', 'Receiver', 'City', 'Status', 'Done On', 'COD', 'Tax Withheld', 'Charge'], $payout->items()->withoutGlobalScopes()->with('consignment'), fn (ShipperPayoutItem $item) => [
            ...$this->parcel($item->consignment), $item->cod_amount, $item->tax_withheld, $item->charge,
        ]);
    }

    public function invoice(Sale $sale): StreamedResponse
    {
        return $this->stream($sale->invoiceNumber().'-parcels', ['Parcel', 'Your Order', 'Receiver', 'City', 'Status', 'Done On', 'Weight (kg)', 'Charge'], Consignment::withoutGlobalScopes()->where('sale_id', $sale->id), fn (Consignment $parcel) => [
            ...$this->parcel($parcel), round($parcel->charged_grams / 1000, 3), $parcel->charged_amount,
        ]);
    }

    public function franchise(Franchise $franchise, string $from, string $to): StreamedResponse
    {
        return $this->stream('franchise-'.\Illuminate\Support\Str::slug($franchise->branch->name).'-'.$from.'-to-'.$to, ['Date', 'What', 'Parcel', 'City', 'Charge Without COD Fee', 'Amount', 'Note'], FranchiseStatementPdfService::entries($franchise, $from, $to)->with('consignment'), fn (FranchiseEntry $entry) => [
            $entry->entry_date->format('Y-m-d'), $entry->type->label(), $entry->consignment?->tracking_number, $this->text($entry->consignment?->city_name), $entry->base_amount, $entry->amount, $this->text($entry->note),
        ]);
    }

    /** @return list<?string> */
    protected function parcel(Consignment $parcel): array
    {
        return [$parcel->tracking_number, $this->text($parcel->reference), $this->text($parcel->receiver_name), $this->text($parcel->city_name), $parcel->status->label(), ($parcel->delivered_at ?? $parcel->returned_at)?->timezone('Asia/Karachi')->format('Y-m-d')];
    }

    protected function text(?string $value): string
    {
        return TableExportService::sanitizeCell($value);
    }

    /** @param  list<string>  $headers */
    protected function stream(string $name, array $headers, Builder|Relation $rows, \Closure $line): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows, $line) {
            $file = fopen('php://output', 'w');
            // Tells Excel it is UTF-8, so Urdu names open right.
            fwrite($file, "\u{FEFF}");
            fputcsv($file, $headers, escape: '');

            foreach ($rows->reorder()->lazyById(500) as $row) {
                fputcsv($file, $line($row), escape: '');
            }

            fclose($file);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
