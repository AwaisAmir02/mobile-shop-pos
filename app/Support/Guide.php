<?php

namespace App\Support;

use App\Enums\FeatureKey;
use App\Enums\ShopScreen;
use App\Enums\ShopTerm;
use App\Http\Middleware\EnsureShopUsesTool;
use App\Models\User;

/**
 * The per-screen guide behind the header "?" button.
 *
 * One PHP file per screen, named after the route, in each language folder:
 * resources/guides/en/sales.index.php and resources/guides/ur/sales.index.php
 * (Roman Urdu). Both files describe the same screen with the same section ids,
 * which GuideTest checks.
 *
 * A file returns:
 *   'title'    => the screen's name as the user knows it,
 *   'summary'  => one or two sentences on what the screen is for,
 *   'sections' => [
 *       [
 *           'id'      => 'checkout',            // stable, same in both languages
 *           'heading' => 'Taking payment',
 *           'intro'   => '…',                   // optional paragraph
 *           'steps'   => ['…', ['text' => '…', 'feature' => 'variants']], // optional numbered how-to
 *           'items'   => [                      // optional: a label exactly as on screen, and what it does
 *               ['label' => 'Complete Sale', 'text' => '…'],
 *           ],
 *       ],
 *   ],
 *
 * A section or an item can be limited to the people it applies to:
 *   'needs'   => 'sales-edit-cancel' (or a list; every one is required),
 *   'feature' => 'barcode'           (a FeatureKey value the shop must have on),
 *   'tool'    => 'progress'          (a trade tool the shop must use, as in shop.tool),
 *   'owner'   => true                (the shop owner only).
 */
final class Guide
{
    /** Language codes and the names on the toggle. Each one is a folder under resources/guides. */
    public const LANGUAGES = ['en' => 'English', 'ur' => 'Roman Urdu'];

    /** The language the panel opens in until the user picks one; the choice is remembered per device. */
    public const DEFAULT_LANGUAGE = 'ur';

    /**
     * Screens that share another screen's guide: route => [guide file, section it opens at].
     * Each counter service's history page is covered by the service's own guide.
     */
    public const SHARED = [
        'repairs.history' => ['repairs.index', 'history'],
        'bills.history' => ['bills.index', 'history'],
        'wallet-loads.history' => ['wallet-loads.index', 'history'],
        'balance-loads.history' => ['balance-loads.index', 'history'],
        'sim-sales.history' => ['sim-sales.index', 'history'],
        'nadra-verifications.history' => ['nadra-verifications.index', 'history'],
        'services.history' => ['services.index', 'history'],
        'sales-orders.edit' => ['sales-orders.create', 'items'],
        'my-route.index' => ['sales-orders.index', 'phone'],
        'layaways.show' => ['layaways.index', 'pickup'],
        'amc-contracts.show' => ['amc-contracts.index', 'contract'],
        'stock-transfers.edit' => ['stock-transfers.create', 'items'],
        // The reports the hub opens share its guide, each at its own section.
        'reports.sales' => ['reports.index', 'sales'],
        'reports.purchases' => ['reports.index', 'purchases'],
        'reports.sales-returns' => ['reports.index', 'sales-returns'],
        'reports.stock' => ['reports.index', 'stock'],
        'reports.stock-movements' => ['reports.index', 'stock-movements'],
        'reports.promotions' => ['reports.index', 'promotions'],
        'reports.client-visits' => ['reports.index', 'services'],
        'reports.appointments' => ['reports.index', 'services'],
        'reports.job-cards' => ['reports.index', 'services'],
        'reports.production' => ['reports.index', 'production'],
        'reports.catering' => ['reports.index', 'catering'],
        'reports.staff-utilisation' => ['reports.index', 'staff-utilisation'],
        // Health group: a patient's records and access log open at their part of the patient's page.
        'patients.records' => ['patients.show', 'records'],
        'patients.access-log' => ['patients.show', 'access-log'],
        // Courier group.
        'reports.courier' => ['reports.index', 'courier'],
        'reports.courier-network' => ['reports.index', 'courier-network'],
        'parcels.show' => ['parcels.index', 'one'],
        'parcels.edit' => ['parcels.create', 'book'],
        'run-sheets.show' => ['run-sheets.index', 'sheet'],
        'parcel-hubs.bag' => ['parcel-hubs.index', 'bags'],
        'parcel-hubs.trip' => ['parcel-hubs.index', 'trips'],
        'franchises.show' => ['franchises.index', 'account'],
        'rider.home' => ['courier-riders.index', 'phone'],
        'cod.pay' => ['cod.index', 'shippers'],
        'cod.payout' => ['cod.index', 'paid'],
    ];

    /** @var array<string, array|null> */
    private static array $files = [];

    /** Whether a screen (route name) has a guide, its own or a shared one. */
    public static function covers(?string $route): bool
    {
        return self::resolve($route) !== null;
    }

    /** @return array{0: string, 1: ?string}|null the guide file and the section to open at */
    public static function resolve(?string $route): ?array
    {
        if (isset(self::SHARED[$route])) {
            return self::exists(self::SHARED[$route][0]) ? self::SHARED[$route] : null;
        }

        return self::exists($route) ? [$route, null] : null;
    }

    public static function path(string $language, string $key): string
    {
        return resource_path("guides/{$language}/{$key}.php");
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && preg_match('/^[a-z0-9.-]+$/', $key) === 1 && is_file(self::path('en', $key));
    }

    /** Every screen with a guide, by route name. */
    public static function keys(): array
    {
        return collect(glob(resource_path('guides/en/*.php')) ?: [])
            ->map(fn (string $file) => basename($file, '.php'))
            ->sort()
            ->values()
            ->all();
    }

    /** The raw file, before anything is hidden for the user. */
    public static function load(string $key, string $language): ?array
    {
        if (! self::exists($key) || ! array_key_exists($language, self::LANGUAGES)) {
            return null;
        }

        $path = self::path($language, $key);

        return self::$files[$path] ??= is_file($path) ? require $path : null;
    }

    /**
     * The guide for a screen (route name) as this user should see it, in every language:
     * ['key' => file, 'section' => where it opens, 'languages' => ['en' => [...], 'ur' => [...]]],
     * or null when the screen has no guide or the user isn't a shop user.
     */
    public static function forUser(?string $route, ?User $user): ?array
    {
        $resolved = self::resolve($route);

        if ($user === null || $user->is_super_admin || $resolved === null) {
            return null;
        }

        [$key, $startSection] = $resolved;

        $languages = [];

        foreach (array_keys(self::LANGUAGES) as $language) {
            $guide = self::load($key, $language);

            if ($guide === null) {
                continue;
            }

            $guide = self::inShopWords($guide, $language, $user);
            $guide['sections'] = collect($guide['sections'] ?? [])
                ->filter(fn (array $section) => self::visibleTo($section, $user))
                ->map(function (array $section) use ($user) {
                    $section['items'] = collect($section['items'] ?? [])
                        ->filter(fn (array $item) => self::visibleTo($item, $user))
                        ->values()
                        ->all();
                    $section['steps'] = collect($section['steps'] ?? [])
                        ->map(fn (string|array $step) => is_array($step) ? $step : ['text' => $step])
                        ->filter(fn (array $step) => self::visibleTo($step, $user))
                        ->pluck('text')
                        ->all();

                    return $section;
                })
                ->filter(fn (array $section) => filled($section['intro'] ?? null) || ! empty($section['steps']) || ! empty($section['items']))
                ->values()
                ->all();

            $languages[$language] = $guide;
        }

        return $languages === [] ? null : ['key' => $key, 'section' => $startSection, 'languages' => $languages];
    }

    /**
     * The same words as the screen in this kind of business: "Add Family",
     * "Receivables". In Roman Urdu "udhaar" is also just the everyday word, so
     * there only the label (Udhaar) changes.
     */
    private static function inShopWords(array $guide, string $language, User $user): array
    {
        array_walk_recursive($guide, function (mixed &$value, int|string $key) use ($language, $user) {
            // Steps are plain strings in a list; ids, features and permissions aren't text.
            if (! is_string($value) || ! (is_int($key) || in_array($key, ['title', 'summary', 'heading', 'intro', 'label', 'text'], true)) || ShopScreen::tryFrom($value) !== null) {
                return;
            }

            $value = $language === 'ur'
                ? str_replace("\0", 'udhaar', ShopTerm::say(str_replace('udhaar', "\0", $value), $user->shop))
                : ShopTerm::say($value, $user->shop);
        });

        return $guide;
    }

    private static function visibleTo(array $node, User $user): bool
    {
        if (($node['owner'] ?? false) && ! $user->is_owner) {
            return false;
        }

        foreach ((array) ($node['needs'] ?? []) as $screen) {
            if (! $user->hasAccessTo($screen)) {
                return false;
            }
        }

        if (isset($node['tool']) && ! $user->shop?->usesTool(EnsureShopUsesTool::tool($node['tool']))) {
            return false;
        }

        if (isset($node['feature'])) {
            $feature = FeatureKey::from($node['feature']);

            if (! $user->shop?->{$feature->column()}) {
                return false;
            }
        }

        return true;
    }
}
