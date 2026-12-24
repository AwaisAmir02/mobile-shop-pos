<?php

namespace App\Fiscal\Providers;

use App\Enums\FiscalEnvironment;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalProvider;
use App\Fiscal\FiscalResult;
use App\Models\TaxAuthorityConnection;

/**
 * Sindh Revenue Board's POS cloud service ("SRB POS API Cloud Based
 * Integration Guide" v1.0): one address, the POS user and password in the
 * body, transType "Test" or "Live". The answer: "srbInvoiceId" with
 * resCode "00" and a "QRCodeLink" the bill prints as its QR code.
 *
 * SRB checks taxAmount = (saleValue + serviceCharges + extraCharges) x rate
 * and netAmount = those + tax - discount. The tax here was worked out on
 * the bill after its discount, so the value sent is after the discount
 * and the discount is sent as 0, which keeps both sums true. A cancelled
 * bill goes as a sales return (invoiceType 2) with its own number.
 */
class SrbPos implements FiscalProvider
{
    use PostsJson;

    protected function name(): string
    {
        return 'SRB';
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'pos_id', 'label' => 'POS ID', 'help' => 'The POS ID generated on the SRB POS portal.', 'secret' => false, 'numeric' => true],
            ['key' => 'business_name', 'label' => 'Business name', 'help' => 'Exactly as registered with SRB, without special characters.', 'secret' => false],
            ['key' => 'pos_user', 'label' => 'POS user', 'help' => 'The posUser SRB gave you.', 'secret' => false],
            ['key' => 'pos_pass', 'label' => 'POS password', 'help' => 'The posPass SRB gave you.', 'secret' => true],
        ];
    }

    public function hasSandbox(): bool
    {
        return true;
    }

    public function invoicePayload(FiscalBill $bill, TaxAuthorityConnection $connection): array
    {
        return $this->payload($bill, $connection, 1, $bill->number);
    }

    public function reversalPayload(FiscalBill $bill, TaxAuthorityConnection $connection, string $reportedNumber, ?string $reason): ?array
    {
        return $this->payload($bill, $connection, 2, $bill->number.'-R');
    }

    /** @return array<string, mixed> */
    protected function payload(FiscalBill $bill, TaxAuthorityConnection $connection, int $type, string $invoiceId): array
    {
        $ntn = FiscalBill::ntn($bill->shop->ntn);

        if ($ntn === '') {
            throw new FiscalException('Add your NTN in Settings > Sales tax before reporting to SRB.');
        }

        $na = fn (?string $value) => filled($value) ? mb_substr((string) $value, 0, 100) : 'N/A';

        return [
            'posId' => (int) FiscalBill::digits($connection->credential('pos_id')),
            'name' => preg_replace('/[^\pL\pN ]+/u', '', (string) ($connection->credential('business_name') ?? $bill->shop->invoiceDisplayName())),
            'ntn' => $ntn,
            'invoiceDateTime' => $bill->issuedAt->format('Y-m-d H:i:s'),
            'invoiceType' => $type,
            'invoiceId' => $invoiceId,
            'rateValue' => $bill->rate,
            'saleValue' => $bill->taxable,
            'taxAmount' => $bill->tax,
            'discountAmount' => 0,
            'serviceCharges' => 0,
            'extraCharges' => 0,
            'netAmount' => $bill->total(),
            'consumerName' => $na($bill->customer?->name),
            'consumerMobile' => $na($bill->customer?->phone),
            'consumerEmail' => 'N/A',
            'consumerNTN' => $na($bill->customer?->ntn ?: $bill->customer?->cnic),
            'address' => $na($bill->customer?->address),
            'cpcCode' => 'N/A',
            'extraInf' => 'N/A',
            'modeOfPay' => $bill->digital() ? 'Card' : 'Cash',
            'transType' => $connection->environment() === FiscalEnvironment::Production ? 'Live' : 'Test',
        ];
    }

    public function send(TaxAuthorityConnection $connection, array $payload, bool $reversal): FiscalResult
    {
        $auth = ['posUser' => (string) $connection->credential('pos_user'), 'posPass' => (string) $connection->credential('pos_pass')];
        $response = $this->post(config('tax_authorities.srb.url'), $payload + $auth);

        if ($response instanceof FiscalResult) {
            return $response;
        }

        if ($failure = $this->failure($response)) {
            return $failure;
        }

        $json = is_array($response->json()) ? $response->json() : null;

        if ($json !== null && (string) ($json['resCode'] ?? '') === '00' && filled($json['srbInvoiceId'] ?? null)) {
            return FiscalResult::accepted((string) $json['srbInvoiceId'], $json['QRCodeLink'] ?? null, $json);
        }

        $error = (string) ($json['error'] ?? '');
        $missing = $json['Required Parameter(s) Missing'] ?? null;
        $message = trim($error.($missing ? ' ('.$missing.')' : ''));
        // A wrong POS ID, NTN or business name is the shop's connection, not the bill.
        $credentials = (bool) preg_match('/POS ID|NTN|Business|Restaurant Name/i', $error);

        return FiscalResult::rejected('SRB: '.($message !== '' ? $message : 'it turned the invoice down (HTTP '.$response->status().').'), $json, $credentials);
    }
}
