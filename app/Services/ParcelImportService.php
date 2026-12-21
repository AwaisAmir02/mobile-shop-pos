<?php

namespace App\Services;

use App\Actions\Consignments;
use App\Exceptions\UsageLimitReached;
use App\Imports\ProductSheetReader;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\Customer;
use App\Models\Shop;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A shipper's file of parcels, one row each (Courier group C1). analyze()
 * reads and checks it and writes nothing; book() reads the same file again
 * and books the rows that pass. A row with a problem is left out and shown
 * with its reason, so the shipper's other parcels aren't held up by it.
 *
 * A row whose order number that shipper already has on a parcel from the
 * last 30 days is refused, so sending a corrected file again doesn't book
 * the good rows twice.
 */
class ParcelImportService
{
    public const MAX_FILE_SIZE_KB = 2048;

    public const MAX_ROWS = 500;

    /** File heading => booking field; the first name is the one the template uses. */
    public const COLUMNS = [
        'receiver_name' => ['receiver name', 'name', 'consignee', 'consignee name', 'customer name'],
        'receiver_phone' => ['phone', 'receiver phone', 'consignee phone', 'mobile', 'contact'],
        'receiver_address' => ['address', 'receiver address', 'consignee address'],
        'city' => ['city', 'destination', 'destination city'],
        'cod_amount' => ['cod amount', 'cod', 'amount', 'collect amount'],
        'weight_kg' => ['weight kg', 'weight', 'weight (kg)'],
        'pieces' => ['pieces', 'pcs', 'quantity'],
        'reference' => ['order number', 'order no', 'reference', 'order id', 'ref'],
        'contents' => ['contents', 'description', 'product', 'item'],
        'special_instructions' => ['instructions', 'remarks', 'notes', 'special instructions'],
    ];

    private const REQUIRED = ['receiver_name', 'receiver_phone', 'receiver_address', 'city', 'weight_kg'];

    /** @return array{error: ?string, rows: list<array{row: int, data: array<string, mixed>, charge: ?float, error: ?string}>} */
    public function analyze(string $path, Customer $customer): array
    {
        try {
            $sheet = Excel::toArray(new ProductSheetReader, $path)[0] ?? [];
        } catch (\Throwable) {
            return ['error' => 'This file couldn\'t be read. Save it as CSV or Excel (.xlsx) and try again.', 'rows' => []];
        }

        $headings = array_map(fn ($heading) => mb_strtolower(trim((string) $heading, " \t\n\r\0\x0B\u{FEFF}")), array_shift($sheet) ?? []);
        $columns = [];

        foreach (self::COLUMNS as $field => $names) {
            foreach ($names as $name) {
                if (($index = array_search($name, $headings, true)) !== false) {
                    $columns[$field] = $index;

                    break;
                }
            }
        }

        if (($missing = array_diff(self::REQUIRED, array_keys($columns))) !== []) {
            return ['error' => 'The file has no column for: '.implode(', ', array_map(fn ($field) => self::COLUMNS[$field][0], $missing)).'. Start from the template.', 'rows' => []];
        }

        $sheet = array_filter($sheet, fn (array $row) => array_filter($row, fn ($cell) => trim((string) $cell) !== '') !== []);

        if ($sheet === []) {
            return ['error' => 'The file has no parcels in it.', 'rows' => []];
        }

        if (count($sheet) > self::MAX_ROWS) {
            return ['error' => 'Up to '.self::MAX_ROWS.' parcels at a time. This file has '.number_format(count($sheet)).'.', 'rows' => []];
        }

        $shop = Shop::findOrFail($customer->shop_id);
        $cities = CourierCity::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [self::plain($name) => $id]);
        $used = Consignment::withoutGlobalScopes()->where('shop_id', $shop->id)->where('customer_id', $customer->id)->whereNotNull('reference')
            ->whereNull('cancelled_at')->where('created_at', '>=', now()->subDays(30))->pluck('tracking_number', 'reference')->mapWithKeys(fn ($tracking, $reference) => [self::plain($reference) => $tracking])->all();
        $rows = [];

        foreach ($sheet as $index => $cells) {
            $data = array_map(fn (int $column) => trim((string) ($cells[$column] ?? '')), $columns);
            // "Rs 1,500" and "0.5 kg" as people type them.
            foreach (['cod_amount', 'weight_kg', 'pieces'] as $field) {
                if (isset($data[$field])) {
                    $data[$field] = preg_replace('/^rs\.?\s*|,|\s*kgs?$/i', '', $data[$field]);
                }
            }

            $cityId = $cities[self::plain($data['city'])] ?? null;
            $reference = self::plain($data['reference'] ?? '');
            $error = null;
            $charge = null;

            if ($data['city'] !== '' && $cityId === null) {
                $error = 'You don\'t take parcels for "'.$data['city'].'". Check the spelling, or add it under Courier Setup.';
            } elseif ($reference !== '' && isset($used[$reference])) {
                $error = 'Order '.$data['reference'].' is already booked ('.$used[$reference].').';
            } else {
                try {
                    $fields = Consignments::check($shop, ['customer_id' => $customer->id, 'city_id' => $cityId] + $data);
                    $charge = round($fields['delivery_charge'] + $fields['fuel_charge'] + $fields['cod_fee'], 2);
                    $used += $reference !== '' ? [$reference => 'an earlier row in this file'] : [];
                } catch (ValidationException $e) {
                    $error = implode(' ', collect($e->errors())->flatten()->unique()->all());
                }
            }

            $rows[] = ['row' => $index + 2, 'data' => ['city_id' => $cityId] + $data, 'charge' => $charge, 'error' => $error];
        }

        return ['error' => null, 'rows' => $rows];
    }

    /** @return array{booked: list<int>, failed: list<array{row: int, error: string}>, error: ?string} booked parcels' ids */
    public function book(string $path, Customer $customer, ?int $userId): array
    {
        $result = $this->analyze($path, $customer);
        $shop = Shop::findOrFail($customer->shop_id);
        $booked = [];
        $failed = [];

        foreach ($result['rows'] as $row) {
            if ($row['error'] === null) {
                try {
                    $booked[] = Consignments::book($shop, ['customer_id' => $customer->id] + $row['data'], $userId)->id;

                    continue;
                } catch (ValidationException $e) {
                    $row['error'] = collect($e->errors())->flatten()->first();
                } catch (UsageLimitReached $e) {
                    // The plan's parcels for the month are used up: the rest wait, what's booked stays booked.
                    return ['booked' => $booked, 'failed' => $failed, 'error' => $e->getMessage()];
                }
            }

            $failed[] = ['row' => $row['row'], 'error' => $row['error']];
        }

        return ['booked' => $booked, 'failed' => $failed, 'error' => $result['error']];
    }

    public function template(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn (array $names) => ucfirst($names[0]), self::COLUMNS));
            fputcsv($out, ['Ayesha Khan', '0300 1234567', 'House 12, Street 4, Gulberg', 'Lahore', '2500', '0.5', '1', 'A-1001', 'Shoes', 'Call before coming']);
            fclose($out);
        }, 'parcels-template.csv', ['Content-Type' => 'text/csv']);
    }

    private static function plain(string $value): string
    {
        return mb_strtolower(preg_replace('/\s+/', ' ', trim($value)));
    }
}
