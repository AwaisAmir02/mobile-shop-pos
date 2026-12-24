<?php

namespace App\Fiscal\Providers;

use App\Enums\FbrActivity;
use App\Enums\FbrSaleType;
use App\Enums\FiscalEnvironment;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalProvider;
use App\Fiscal\FiscalResult;
use App\Models\TaxAuthorityConnection;
use Illuminate\Http\Client\Response;

/**
 * FBR Digital Invoicing through PRAL's DI API (v1.12): postinvoicedata and
 * validateinvoicedata, "_sb" on the end for the sandbox, a Bearer token.
 *
 * Under Sales Tax General Order 46/2026 PRAL issues tokens only to the
 * licensed integrator each registered person appoints (PRAL acts as one
 * for free on request), never to a software provider. So the shop enters
 * the token its integrator gives it; we never ask PRAL for one.
 *
 * The answer: "invoiceNumber" with validationResponse.statusCode "00".
 * The bill prints the DI logo and a QR code of that number (version 2,
 * 1 x 1 inch). v1.12 has no credit note, so a cancelled bill is recorded
 * through the integrator or IRIS by hand.
 */
class FbrDigitalInvoicing implements FiscalProvider
{
    use PostsJson;

    protected function name(): string
    {
        return 'FBR';
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'token', 'label' => 'Security token', 'help' => 'The token PRAL issued for your NTN, as your licensed integrator gave it to you. Sandbox and production tokens differ.', 'secret' => true],
        ];
    }

    public function hasSandbox(): bool
    {
        return true;
    }

    public function invoicePayload(FiscalBill $bill, TaxAuthorityConnection $connection): array
    {
        $shop = $bill->shop;
        $provinces = config('tax_authorities.fbr.provinces');
        $seller = self::registration($shop->ntn);

        if (! in_array(strlen($seller), [7, 13], true)) {
            throw new FiscalException('Add your 7-digit NTN (or 13-digit CNIC) in Settings > Sales tax before reporting to FBR.');
        }

        if ($shop->province === null) {
            throw new FiscalException('Choose your province in Settings > Sales tax before reporting to FBR.');
        }

        $buyerId = filled($bill->customer?->ntn) ? self::registration($bill->customer->ntn) : FiscalBill::digits($bill->customer?->cnic);
        $registered = filled($bill->customer?->ntn);
        $retailer = FbrActivity::tryFrom((string) $connection->setting('activity')) === FbrActivity::Retailer && ! $registered;
        $items = [];
        $scenario = null;

        foreach ($bill->lines as $line) {
            $type = $line['product']?->fbr_sale_type ?? FbrSaleType::Standard;

            if (blank($line['hs_code'])) {
                throw new FiscalException('"'.$line['name'].'" has no HS code. Add it on the product, then send the bill again.');
            }

            if ($type->untaxed() && $line['tax'] > 0) {
                throw new FiscalException('"'.$line['name'].'" is '.strtolower($type->label()).' goods, but the bill charged it tax. '
                    .'Sell it on a bill of its own without sales tax.');
            }

            $scenario ??= $type->scenario($registered, $retailer);
            $items[] = [
                'hsCode' => self::hsCode($line['hs_code']),
                'productDescription' => $line['name'],
                'rate' => self::percent($type->untaxed() ? 0 : $bill->rate),
                'uoM' => $line['product']?->fbr_uom ?: config('tax_authorities.fbr.default_uom'),
                'quantity' => round($line['quantity'], 4),
                'totalValues' => round($line['taxable'] + $line['tax'], 2),
                'valueSalesExcludingST' => $line['taxable'],
                'fixedNotifiedValueOrRetailPrice' => $type === FbrSaleType::ThirdSchedule ? round((float) $line['product']?->price * $line['quantity'], 2) : 0.0,
                'salesTaxApplicable' => $line['tax'],
                'salesTaxWithheldAtSource' => 0.0,
                'extraTax' => 0.0,
                'furtherTax' => 0.0,
                'sroScheduleNo' => '',
                'fedPayable' => 0.0,
                'discount' => 0.0,
                'saleType' => $type->fbrName(),
                'sroItemSerialNo' => '',
            ];
        }

        return array_filter([
            'invoiceType' => 'Sale Invoice',
            'invoiceDate' => $bill->issuedAt->toDateString(),
            'sellerNTNCNIC' => $seller,
            'sellerBusinessName' => $shop->invoiceDisplayName(),
            'sellerProvince' => $provinces[$shop->province->value] ?? $shop->province->label(),
            'sellerAddress' => (string) ($shop->invoiceAddress() ?? $shop->address ?? ''),
            'buyerNTNCNIC' => $buyerId,
            'buyerBusinessName' => $bill->buyerName(),
            'buyerProvince' => $provinces[($bill->customer?->province ?? $shop->province)->value] ?? '',
            'buyerAddress' => (string) ($bill->customer?->address ?? ''),
            'buyerRegistrationType' => $registered ? 'Registered' : 'Unregistered',
            'invoiceRefNo' => '',
            'scenarioId' => $connection->environment() === FiscalEnvironment::Sandbox ? $scenario : null,
            'items' => $items,
        ], fn ($value) => $value !== null);
    }

    public function reversalPayload(FiscalBill $bill, TaxAuthorityConnection $connection, string $reportedNumber, ?string $reason): ?array
    {
        return null;
    }

    public function send(TaxAuthorityConnection $connection, array $payload, bool $reversal): FiscalResult
    {
        return $this->call($connection, 'post', $payload);
    }

    /** validateinvoicedata: FBR checks the bill without recording it. */
    public function validate(TaxAuthorityConnection $connection, array $payload): FiscalResult
    {
        return $this->call($connection, 'validate', $payload);
    }

    public static function url(TaxAuthorityConnection $connection, string $method): string
    {
        $suffix = $connection->environment() === FiscalEnvironment::Sandbox ? config('tax_authorities.fbr.sandbox_suffix') : '';

        return config('tax_authorities.fbr.'.$method).$suffix;
    }

    protected function call(TaxAuthorityConnection $connection, string $method, array $payload): FiscalResult
    {
        $response = $this->post(self::url($connection, $method), $payload, ['Authorization' => 'Bearer '.$connection->credential('token')]);

        if ($response instanceof FiscalResult) {
            return $response;
        }

        return $this->failure($response) ?? $this->verdict($response, $method === 'validate');
    }

    protected function verdict(Response $response, bool $validating): FiscalResult
    {
        $json = $response->json();
        $validation = is_array($json) ? ($json['validationResponse'] ?? null) : null;

        if (! is_array($validation)) {
            return FiscalResult::rejected('FBR sent an answer we couldn\'t read (HTTP '.$response->status().').', is_array($json) ? $json : null);
        }

        $itemErrors = collect($validation['invoiceStatuses'] ?? [])
            ->filter(fn ($row) => is_array($row) && ($row['statusCode'] ?? '00') !== '00')
            ->map(fn ($row) => 'Line '.($row['itemSNo'] ?? '?').': '.trim(($row['errorCode'] ?? '').' '.($row['error'] ?? '')))
            ->values();

        if (($validation['statusCode'] ?? null) === '00' && $itemErrors->isEmpty() && ($validating || filled($json['invoiceNumber'] ?? null))) {
            return FiscalResult::accepted((string) ($json['invoiceNumber'] ?? ''), $json['invoiceNumber'] ?? null, $json);
        }

        $error = trim(($validation['errorCode'] ?? '').' '.($validation['error'] ?? ''));

        $message = collect([$error])->filter()->merge($itemErrors)->implode('; ');

        return FiscalResult::rejected('FBR: '.($message !== '' ? $message : 'it turned the invoice down.'), $json);
    }

    /** An NTN as FBR wants it (7 digits, without the check digit after the hyphen), or a 13-digit CNIC as is. */
    public static function registration(?string $value): string
    {
        $digits = FiscalBill::digits($value);

        return strlen($digits) === 13 ? $digits : FiscalBill::ntn($value);
    }

    /** "8517.1300": FBR's HS codes are four digits, a dot, then four. */
    public static function hsCode(string $code): string
    {
        $digits = FiscalBill::digits($code);

        return strlen($digits) > 4 ? substr($digits, 0, 4).'.'.str_pad(substr($digits, 4, 4), 4, '0') : $digits;
    }

    public static function percent(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%';
    }
}
