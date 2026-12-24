<?php

namespace App\Fiscal;

/**
 * An authority's answer to one bill. Accepted carries its number and what
 * the QR code prints; not accepted carries why. "retry" means it couldn't
 * be reached or failed on its side, so the same bill can be sent again as is.
 */
final class FiscalResult
{
    /** @param  array<mixed>|null  $response */
    private function __construct(
        public readonly bool $accepted,
        public readonly ?string $number,
        public readonly ?string $qr,
        public readonly ?string $error,
        public readonly bool $retry,
        public readonly bool $credentialsRefused,
        public readonly ?array $response,
    ) {}

    public static function accepted(string $number, ?string $qr, ?array $response): self
    {
        return new self(true, $number, $qr ?? $number, null, false, false, $response);
    }

    public static function rejected(string $error, ?array $response = null, bool $credentials = false): self
    {
        return new self(false, null, null, $error, false, $credentials, $response);
    }

    public static function retryLater(string $error, ?array $response = null): self
    {
        return new self(false, null, null, $error, true, false, $response);
    }
}
