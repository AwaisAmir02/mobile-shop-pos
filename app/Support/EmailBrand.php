<?php

namespace App\Support;

use App\Models\Shop;

/**
 * The logo at the top of an email, as bytes for an inline (cid:) image: mail
 * apps show those without "load remote images", and Gmail drops data: URIs.
 * The uri is only for rendering a mail outside a real send (previews, tests).
 *
 * HisabOKitab's own logo lives under resources/, not public/: the live web
 * root is a separate copy of public/, so a file added there never reaches it.
 *
 * @phpstan-type Logo array{data: string, mime: string, uri: string}
 */
class EmailBrand
{
    public const PLATFORM_LOGO = 'images/email/logo.png';

    /** @var Logo|null|false */
    protected static array|null|false $platform = false;

    /** @return Logo|null */
    public static function platformLogo(): ?array
    {
        if (static::$platform === false) {
            $path = resource_path(self::PLATFORM_LOGO);
            static::$platform = is_file($path) ? static::fromBytes((string) file_get_contents($path), 'image/png') : null;
        }

        return static::$platform;
    }

    /**
     * The shop's own logo, under the same rule as every other branded surface
     * (PDFs, the ledger link, public pages): Branding on and a logo saved.
     *
     * @return Logo|null
     */
    public static function shopLogo(Shop $shop): ?array
    {
        $uri = $shop->branding_enabled ? $shop->logoDataUri() : null;

        if ($uri === null || ! preg_match('/^data:([^;]+);base64,(.+)$/s', $uri, $m)) {
            return null;
        }

        return ['data' => (string) base64_decode($m[2]), 'mime' => $m[1], 'uri' => $uri];
    }

    /** @return Logo */
    protected static function fromBytes(string $data, string $mime): array
    {
        return ['data' => $data, 'mime' => $mime, 'uri' => 'data:'.$mime.';base64,'.base64_encode($data)];
    }
}
