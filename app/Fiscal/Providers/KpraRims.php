<?php

namespace App\Fiscal\Providers;

use App\Enums\TaxAuthority;
use App\Fiscal\FiscalBill;
use App\Fiscal\FiscalException;
use App\Fiscal\FiscalProvider;
use App\Fiscal\FiscalResult;
use App\Models\TaxAuthorityConnection;
use App\Services\Billing\Entitlements;

/**
 * Khyber Pakhtunkhwa Revenue Authority's Restaurant Invoice Monitoring
 * System, live API (posregistration.kpra.gov.pk/docs): pos_id and key in
 * the body, HTTP 201 when recorded. KPRA keeps no separate test address:
 * a test POS ID and key from its API test page post to the same one.
 *
 * KPRA's own id for the bill is "transaction_id"; the bill's QR code is
 * KPRA's verification link for the POS ID and the shop's invoice number.
 * A cancelled bill goes to the credit note API as a full credit note.
 */
class KpraRims implements FiscalProvider
{
    use PostsJson;

    protected function name(): string
    {
        return 'KPRA';
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'pos_id', 'label' => 'POS ID', 'help' => 'From the KPRA POS Registration Portal: My Business > your restaurant.', 'secret' => false],
            ['key' => 'key', 'label' => 'Key', 'help' => 'Downloaded with the POS ID from the same page.', 'secret' => true],
        ];
    }

    public function hasSandbox(): bool
    {
        return false;
    }

    public function invoicePayload(FiscalBill $bill, TaxAuthorityConnection $connection): array
    {
        if (blank($connection->credential('pos_id'))) {
            throw new FiscalException('Add your KPRA POS ID in Settings > Integrations > Tax authorities.');
        }

        return array_filter([
            'ntn' => FiscalBill::ntn($bill->shop->ntn) ?: null,
            'pos_id' => (string) $connection->credential('pos_id'),
            'invoice_no' => mb_substr($bill->number, 0, 50),
            'amount' => $bill->taxable,
            'tax_rate' => $bill->rate,
            'tax_amount' => $bill->tax,
            'total_amount' => $bill->total(),
            'date_time' => $bill->issuedAt->format('Y-m-d H:i:s'),
            'payment_mode' => $bill->digital() ? 2 : 1,
        ], fn ($value) => $value !== null);
    }

    public function reversalPayload(FiscalBill $bill, TaxAuthorityConnection $connection, string $reportedNumber, ?string $reason): ?array
    {
        return array_filter([
            'ntn' => FiscalBill::ntn($bill->shop->ntn) ?: null,
            'pos_id' => (string) $connection->credential('pos_id'),
            'invoice_no' => mb_substr($bill->number, 0, 50),
            'credit_note_no' => mb_substr($bill->number.'-C', 0, 100),
            'note_type' => 'full',
            'reason' => mb_substr(filled($reason) ? (string) $reason : 'Bill cancelled', 0, 255),
            'amount' => $bill->taxable,
            'tax_rate' => $bill->rate,
            'tax_amount' => $bill->tax,
            'total_amount' => $bill->total(),
            'note_date' => now(Entitlements::TIMEZONE)->format('Y-m-d H:i:s'),
        ], fn ($value) => $value !== null);
    }

    public function send(TaxAuthorityConnection $connection, array $payload, bool $reversal): FiscalResult
    {
        $url = config('tax_authorities.kpra.'.($reversal ? 'credit_note' : 'invoice'));
        $response = $this->post($url, $payload + ['key' => (string) $connection->credential('key')]);

        if ($response instanceof FiscalResult) {
            return $response;
        }

        if ($failure = $this->failure($response)) {
            return $failure;
        }

        $json = is_array($response->json()) ? $response->json() : null;
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        // 200 / 409 on a credit note: already recorded, which is what was wanted.
        $recorded = $response->status() === 201 || ($reversal && in_array($response->status(), [200, 409], true));

        if ($recorded) {
            $number = (string) ($data['transaction_id'] ?? $payload['invoice_no']);
            $qr = FiscalBill::verifyLink(TaxAuthority::Kpra, (string) $payload['invoice_no'], ['pos_id' => $payload['pos_id']]);

            return FiscalResult::accepted($number, $qr, $json);
        }

        $message = (string) ($json['message'] ?? $json['error'] ?? '');

        return FiscalResult::rejected('KPRA: '.($message !== '' ? $message : 'it turned the invoice down (HTTP '.$response->status().').'), $json);
    }
}
