<?php

namespace App\Fiscal;

use App\Enums\FiscalEnvironment;
use App\Enums\FiscalKind;
use App\Enums\FiscalStatus;
use App\Enums\TaxAuthority;
use App\Models\FiscalSubmission;
use App\Models\Sale;
use App\Services\Marketing\QrCodeService;
use chillerlan\QRCode\QRCodeException;

/**
 * What a reported bill prints: the authority's number and a QR code of
 * what the authority asks for (FBR: its invoice number, QR version 2 at
 * 1 x 1 inch beside the Digital Invoicing logo; PRA, SRB and KPRA: their
 * verification link). A bill reported to a sandbox is marked as a test.
 */
final class FiscalPrint
{
    public const FBR_LOGO = 'images/fbr-di-logo.jpg';

    /** FBR's QR code: version 2 (25 x 25), printed 1 x 1 inch. */
    public const FBR_QR_VERSION = 2;

    public const FBR_QR_MM = 25.4;

    /** @return array{authority: string, number: string, qr: ?string, qr_mm: float, logo: ?string, test: bool}|null */
    public static function for(Sale $sale): ?array
    {
        if (blank($sale->fiscal_invoice_no) || $sale->fiscal_authority === null) {
            return null;
        }

        $fbr = $sale->fiscal_authority === TaxAuthority::Fbr;
        $text = (string) ($sale->fiscal_qr ?: $sale->fiscal_invoice_no);
        $qr = app(QrCodeService::class);
        $logo = resource_path(self::FBR_LOGO);

        return [
            'authority' => $sale->fiscal_authority->label(),
            'number' => (string) $sale->fiscal_invoice_no,
            'qr' => $fbr ? self::fbrQr($qr, $text) : $qr->dataUri($text, 3),
            'qr_mm' => $fbr ? self::FBR_QR_MM : 22.0,
            'logo' => $fbr && is_file($logo) ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($logo)) : null,
            'test' => self::isTest($sale),
        ];
    }

    public static function isTest(Sale $sale): bool
    {
        return FiscalSubmission::withoutGlobalScopes()->where('sale_id', $sale->id)->where('kind', FiscalKind::Invoice->value)
            ->where('status', FiscalStatus::Accepted->value)->where('environment', FiscalEnvironment::Sandbox->value)->exists();
    }

    /** Version 2 holds an FBR invoice number; a longer text falls back to the size that fits. */
    protected static function fbrQr(QrCodeService $qr, string $text): string
    {
        try {
            return $qr->dataUri($text, 4, self::FBR_QR_VERSION);
        } catch (QRCodeException) {
            return $qr->dataUri($text, 4);
        }
    }
}
