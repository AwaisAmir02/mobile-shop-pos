<?php

namespace App\Fiscal\Providers;

use App\Enums\FiscalEnvironment;
use App\Enums\TaxAuthority;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalProvider;
use App\Fiscal\FiscalResult;
use App\Models\TaxAuthorityConnection;

/**
 * Punjab Revenue Authority's e-IMS, posted from the cloud (PRAL's
 * "Software Fiscal Device" spec v1.2, section 7.2.2): the invoice model
 * to Live/PostData with the POS ID's Bearer token. PRA registers each POS
 * at reg.pra.punjab.gov.pk; the production token is on its POS Details
 * tab, and test POS IDs come with the sandbox token in the spec.
 *
 * A server outside Pakistan has to have its IP whitelisted by PRA first
 * (email eims@pra.punjab.gov.pk). The answer: "InvoiceNumber" with Code
 * "100". A cancelled bill goes as a credit invoice (InvoiceType 3) that
 * refers to the original by RefUSIN.
 */
class PraIms implements FiscalProvider
{
    use PostsJson;

    public const PAYMENT_CASH = 1;

    public const PAYMENT_CARD = 2;

    public const PAYMENT_MIXED = 5;

    protected function name(): string
    {
        return 'PRA';
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'pos_id', 'label' => 'POS ID', 'help' => 'The POS registration number PRA gave this counter (a test POS ID for the sandbox).', 'secret' => false, 'numeric' => true],
            ['key' => 'token', 'label' => 'Token', 'help' => 'On the PRA portal, POS Registration > POS Details, against this POS ID.', 'secret' => true],
        ];
    }

    public function hasSandbox(): bool
    {
        return true;
    }

    public function invoicePayload(FiscalBill $bill, TaxAuthorityConnection $connection): array
    {
        return $this->payload($bill, $connection, 1, $bill->number, null);
    }

    public function reversalPayload(FiscalBill $bill, TaxAuthorityConnection $connection, string $reportedNumber, ?string $reason): ?array
    {
        return $this->payload($bill, $connection, 3, $bill->number.'-C', $bill->number);
    }

    /** @return array<string, mixed> */
    protected function payload(FiscalBill $bill, TaxAuthorityConnection $connection, int $type, string $usin, ?string $refUsin): array
    {
        $posId = FiscalBill::digits($connection->credential('pos_id'));

        if ($posId === '') {
            throw new FiscalException('Add your PRA POS ID in Settings > Integrations > Tax authorities.');
        }

        $restaurantPct = $bill->shop->isFood() ? config('tax_authorities.pra.restaurant_pct') : '';
        $items = [];

        foreach ($bill->lines as $line) {
            $digits = FiscalBill::digits($line['hs_code']);

            if ($digits === '' && $restaurantPct === '') {
                throw new FiscalException('"'.$line['name'].'" has no HS / PCT code. Add the code of your service from PRA\'s Second Schedule on the product.');
            }

            $items[] = [
                'ItemCode' => mb_substr($line['code'], 0, 50),
                'ItemName' => $line['name'],
                'Quantity' => $line['quantity'],
                'PCTCode' => $digits === '' ? $restaurantPct : str_pad(substr($digits, 0, 8), 8, '0'),
                'TaxRate' => $bill->rate,
                'SaleValue' => $line['taxable'],
                'TotalAmount' => round($line['taxable'] + $line['tax'], 2),
                'TaxCharged' => $line['tax'],
                'Discount' => 0.0,
                'FurtherTax' => 0.0,
                'InvoiceType' => $type,
                'RefUSIN' => $refUsin,
            ];
        }

        return [
            'InvoiceNumber' => '',
            'POSID' => (int) $posId,
            'USIN' => $usin,
            'DateTime' => $bill->issuedAt->format('Y-m-d H:i:s'),
            'BuyerPNTN' => (string) ($bill->customer?->ntn ?? ''),
            'BuyerCNIC' => FiscalBill::digits($bill->customer?->cnic),
            'BuyerName' => $bill->buyerName(),
            'BuyerPhoneNumber' => (string) ($bill->customer?->phone ?? ''),
            'TotalBillAmount' => $bill->total(),
            'TotalQuantity' => round(array_sum(array_column($bill->lines, 'quantity')), 4),
            'TotalSaleValue' => $bill->taxable,
            'TotalTaxCharged' => $bill->tax,
            'Discount' => $bill->discount,
            'FurtherTax' => 0.0,
            'PaymentMode' => $bill->paidMixed ? self::PAYMENT_MIXED : ($bill->paidByCard ? self::PAYMENT_CARD : self::PAYMENT_CASH),
            'RefUSIN' => $refUsin,
            'InvoiceType' => $type,
            'Items' => $items,
        ];
    }

    public static function url(TaxAuthorityConnection $connection): string
    {
        return config('tax_authorities.pra.'.($connection->environment() === FiscalEnvironment::Production ? 'production' : 'sandbox'));
    }

    public function send(TaxAuthorityConnection $connection, array $payload, bool $reversal): FiscalResult
    {
        $response = $this->post(self::url($connection), $payload, ['Authorization' => 'Bearer '.$connection->credential('token')]);

        if ($response instanceof FiscalResult) {
            return $response;
        }

        if ($failure = $this->failure($response)) {
            return $failure;
        }

        $json = $response->json();
        // PRA's service has been seen to answer with the JSON as a string of its own.
        $json = is_string($json) ? json_decode($json, true) : $json;

        if (is_array($json) && (string) ($json['Code'] ?? '') === '100' && filled($json['InvoiceNumber'] ?? null)) {
            $number = (string) $json['InvoiceNumber'];

            return FiscalResult::accepted($number, FiscalBill::verifyLink(TaxAuthority::Pra, $number), $json);
        }

        $errors = is_array($json) ? collect([$json['Response'] ?? null])->merge((array) ($json['Errors'] ?? []))->filter()->implode('; ') : '';

        return FiscalResult::rejected('PRA: '.($errors !== '' ? $errors : 'it turned the invoice down (HTTP '.$response->status().').'), is_array($json) ? $json : null);
    }
}
