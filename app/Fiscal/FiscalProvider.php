<?php

namespace App\Fiscal;

use App\Models\TaxAuthorityConnection;

/** One tax authority's invoice API (App\Fiscal\Providers). */
interface FiscalProvider
{
    /** @return list<array{key: string, label: string, help: string, secret: bool, numeric?: bool}> */
    public function credentialFields(): array;

    /** Whether the authority has a separate test system the shop can choose. */
    public function hasSandbox(): bool;

    /**
     * What is sent for the bill, without the credentials (they are added by
     * send()), so it can be kept and shown.
     *
     * @return array<string, mixed>
     *
     * @throws FiscalException when the bill can't be reported as it is
     */
    public function invoicePayload(FiscalBill $bill, TaxAuthorityConnection $connection): array;

    /**
     * The cancellation of a reported bill, or null where the authority's API
     * has no way to take one.
     *
     * @return array<string, mixed>|null
     */
    public function reversalPayload(FiscalBill $bill, TaxAuthorityConnection $connection, string $reportedNumber, ?string $reason): ?array;

    /** @param  array<string, mixed>  $payload */
    public function send(TaxAuthorityConnection $connection, array $payload, bool $reversal): FiscalResult;
}
