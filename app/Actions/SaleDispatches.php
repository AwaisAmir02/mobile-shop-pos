<?php

namespace App\Actions;

use App\Models\Sale;
use App\Models\SaleDispatch;
use Illuminate\Validation\ValidationException;

/**
 * The transporter a sale's goods went with (WholesaleTool::Bilty): recorded
 * or corrected on the sale page, cleared if entered by mistake. One per sale.
 */
class SaleDispatches
{
    /** @param  array{transporter: string, bilty_no?: ?string, bilty_date?: ?string, vehicle_no?: ?string, packages?: mixed}  $data */
    public static function record(Sale $sale, array $data, ?int $userId): SaleDispatch
    {
        $transporter = trim((string) ($data['transporter'] ?? ''));

        if ($transporter === '') {
            throw ValidationException::withMessages(['transporter' => 'Enter the transporter or goods company.']);
        }

        $packages = $data['packages'] ?? null;

        if ($packages !== null && $packages !== '' && (! ctype_digit((string) $packages) || (int) $packages < 1 || (int) $packages > 65000)) {
            throw ValidationException::withMessages(['packages' => 'Packages is a whole number.']);
        }

        $clean = fn (?string $value, int $max) => filled($value) ? mb_substr(trim($value), 0, $max) : null;

        return SaleDispatch::updateOrCreate(['sale_id' => $sale->id], [
            'shop_id' => $sale->shop_id,
            'transporter' => mb_substr($transporter, 0, 80),
            'bilty_no' => $clean($data['bilty_no'] ?? null, 40),
            'bilty_date' => filled($data['bilty_date'] ?? null) ? $data['bilty_date'] : null,
            'vehicle_no' => filled($data['vehicle_no'] ?? null) ? mb_strtoupper($clean($data['vehicle_no'], 20)) : null,
            'packages' => $packages !== null && $packages !== '' ? (int) $packages : null,
            'user_id' => $userId,
        ]);
    }

    public static function clear(Sale $sale): void
    {
        SaleDispatch::where('sale_id', $sale->id)->delete();
    }
}
