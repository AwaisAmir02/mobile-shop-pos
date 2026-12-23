@props(['title' => null, 'description' => null, 'schema' => [], 'breadcrumbs' => [], 'noindex' => false])

@php
    $brand = config('branding.name');
    $pageTitle = $title ? $title.' | '.$brand : 'POS & Business Management Software in Pakistan | '.$brand;
    $metaDescription = $description ?? 'POS, inventory and accounts software for shops, wholesalers, online sellers, services, schools, restaurants, factories and agencies in Pakistan: sales, stock, udhaar, cash and payroll in one app.';
    $links = [
        ['route' => 'site.features', 'label' => 'Features'],
        ['route' => 'site.industries', 'label' => 'Industries'],
        ['route' => 'site.pricing', 'label' => 'Pricing'],
        ['route' => 'site.about', 'label' => 'About'],
        ['route' => 'site.contact', 'label' => 'Contact'],
    ];
    $siteFeatures = \App\Support\SiteFeatures::all();
    $currentUrl = url()->current();
    // The two header dropdowns: capabilities ("what it does", a flat list) and business types ("who it's for",
    // one column per business group with its business types underneath).
    $menus = [
        'site.features' => [
            'id' => 'site-features-menu', 'mobileId' => 'site-mobile-features', 'toggleLabel' => 'Show all features', 'allLabel' => 'All features',
            'grid' => 'grid-cols-2 lg:grid-cols-3 xl:grid-cols-4',
            'active' => request()->routeIs('site.features', 'site.feature'),
            'items' => collect($siteFeatures)->map(fn ($feature, $slug) => ['url' => route('site.feature', $slug), 'name' => $feature['name'], 'icon' => $feature['icon'], 'summary' => $feature['summary'], 'badge' => $feature['badge'] ?? null])->values()->all(),
        ],
        'site.industries' => [
            'id' => 'site-industries-menu', 'mobileId' => 'site-mobile-industries', 'toggleLabel' => 'Show all industries', 'allLabel' => 'All industries',
            'active' => request()->routeIs('site.industries', 'site.industry'),
            'columns' => \App\Support\SiteIndustries::menu(),
        ],
    ];
    $chevron = '<svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" class="h-4 w-4 transition-transform duration-200 group-data-[open]:rotate-180"><path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" /></svg>';
    $contact = config('site.contact');
    $googleTag = config('services.google_tag');
    $googleTagOn = filled($googleTag['container_id']) && ! app()->environment('local');
    $canonical = url()->current();
    $ogImage = \Illuminate\Support\Facades\Vite::asset('resources/images/site/og-image.png');
    $logo1x = \Illuminate\Support\Facades\Vite::asset('resources/images/site/logo@1x.webp');
    $logo2x = \Illuminate\Support\Facades\Vite::asset('resources/images/site/logo@2x.webp');
    $organizationId = url('/').'#organization';

    $graph = [
        [
            '@type' => 'Organization',
            '@id' => $organizationId,
            'name' => $brand,
            'url' => url('/'),
            'logo' => ['@type' => 'ImageObject', 'url' => asset(config('branding.icon_512')), 'width' => 512, 'height' => 512],
            'slogan' => config('branding.slogan'),
            'email' => $contact['email'],
            'telephone' => $contact['phone'],
            'address' => ['@type' => 'PostalAddress', 'addressLocality' => 'Karachi', 'addressCountry' => 'PK'],
            'areaServed' => ['@type' => 'Country', 'name' => 'Pakistan'],
            'contactPoint' => [[
                '@type' => 'ContactPoint',
                'contactType' => 'customer support',
                'telephone' => $contact['phone'],
                'email' => $contact['email'],
                'areaServed' => 'PK',
                'availableLanguage' => ['English', 'Urdu'],
            ]],
        ],
        [
            '@type' => 'WebSite',
            '@id' => url('/').'#website',
            'name' => $brand,
            'url' => url('/'),
            'inLanguage' => 'en',
            'publisher' => ['@id' => $organizationId],
        ],
    ];

    if ($breadcrumbs !== []) {
        $graph[] = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($breadcrumbs)->values()->map(fn ($crumb, $i) => [
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $crumb[0],
                'item' => $crumb[1],
            ])->all(),
        ];
    }

    $structuredData = json_encode(
        ['@context' => 'https://schema.org', '@graph' => array_merge($graph, $schema)],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP,
    );
@endphp

<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        @if ($googleTagOn)
            <!-- Google Tag Manager -->
            <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
            new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
            j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
            'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
            })(window,document,'script','dataLayer',@js($googleTag['container_id']));</script>
            <!-- End Google Tag Manager -->
        @endif
        <title>{{ $pageTitle }}</title>
        <meta name="description" content="{{ $metaDescription }}">
        @if ($noindex)
            <meta name="robots" content="noindex, follow">
        @else
            <link rel="canonical" href="{{ $canonical }}">
        @endif
        <meta name="theme-color" content="#0033a9">

        <meta property="og:type" content="website">
        <meta property="og:site_name" content="{{ $brand }}">
        <meta property="og:locale" content="en_PK">
        <meta property="og:title" content="{{ $pageTitle }}">
        <meta property="og:description" content="{{ $metaDescription }}">
        <meta property="og:url" content="{{ $canonical }}">
        <meta property="og:image" content="{{ $ogImage }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="{{ $brand }}: POS, inventory, udhaar and WhatsApp orders for businesses in Pakistan">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $pageTitle }}">
        <meta name="twitter:description" content="{{ $metaDescription }}">
        <meta name="twitter:image" content="{{ $ogImage }}">

        <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
        <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32x32.png') }}">
        <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

        <script>document.documentElement.classList.add('js')</script>

        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />

        @vite(['resources/css/app.css', 'resources/js/site.js'])

        <script type="application/ld+json">{!! $structuredData !!}</script>
    </head>
    <body class="bg-white font-sans text-slate-900 antialiased">
        @if ($googleTagOn)
            <!-- Google Tag Manager (noscript) -->
            <noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ $googleTag['container_id'] }}"
            height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
            <!-- End Google Tag Manager (noscript) -->
        @endif
        <a href="#main" class="sr-only z-[60] rounded-lg bg-white px-4 py-2 text-sm font-semibold text-brand-700 shadow focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Skip to content</a>

        <header data-site-header class="sticky top-0 z-50 border-b border-transparent bg-white/85 backdrop-blur-md transition-[border-color,box-shadow] duration-300">
            <nav class="relative mx-auto flex h-16 max-w-7xl items-center justify-between gap-6 px-4 sm:px-6 lg:h-[4.5rem] lg:px-8" aria-label="Main">
                <a href="{{ route('home') }}" class="shrink-0" aria-label="{{ $brand }} home">
                    <img src="{{ $logo1x }}" srcset="{{ $logo1x }} 1x, {{ $logo2x }} 2x" alt="{{ $brand }}" class="h-8 w-auto sm:h-9" width="144" height="38" fetchpriority="high">
                </a>

                <div class="hidden items-center gap-1 lg:flex">
                    @foreach ($links as $link)
                        @if ($menu = $menus[$link['route']] ?? null)
                            <div class="group" data-dropdown>
                                <div @class([
                                    'flex items-center rounded-full transition-colors',
                                    'bg-brand-50 text-brand-700' => $menu['active'],
                                    'text-slate-600 hover:bg-slate-100 hover:text-slate-900 group-data-[open]:bg-slate-100 group-data-[open]:text-slate-900' => ! $menu['active'],
                                ])>
                                    <a href="{{ route($link['route']) }}" class="py-2 pl-4 pr-1 text-sm font-medium" @if (request()->routeIs($link['route'])) aria-current="page" @endif>{{ $link['label'] }}</a>
                                    <button type="button" data-dropdown-toggle class="rounded-r-full py-2 pl-1 pr-3" aria-expanded="false" aria-controls="{{ $menu['id'] }}" aria-label="{{ $menu['toggleLabel'] }}">{!! $chevron !!}</button>
                                </div>
                                <div id="{{ $menu['id'] }}" class="invisible absolute inset-x-4 top-full z-50 translate-y-1 pt-1 opacity-0 sm:inset-x-6 lg:inset-x-8 transition duration-150 group-data-[open]:visible group-data-[open]:translate-y-0 group-data-[open]:opacity-100">
                                    <div class="flex max-h-[calc(100vh-5.5rem)] flex-col overflow-hidden rounded-2xl bg-white shadow-2xl shadow-brand-950/15 ring-1 ring-slate-900/5">
                                        @if (isset($menu['columns']))
                                            <div class="grid min-h-0 grid-cols-3 gap-2 overflow-y-auto overscroll-contain p-3">
                                                @foreach ($menu['columns'] as $column)
                                                    <div class="min-w-0">
                                                        <a href="{{ $column['url'] }}" @class(['flex items-center gap-3 rounded-xl p-3 transition hover:bg-slate-50', 'bg-brand-50' => $column['url'] === $currentUrl]) @if ($column['url'] === $currentUrl) aria-current="page" @endif>
                                                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-600"><x-site.icon :name="$column['icon']" class="h-5 w-5" /></span>
                                                            <span class="min-w-0 text-sm font-semibold text-slate-900">{{ $column['name'] }}@if ($column['badge'])<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $column['badge'] }}</span>@endif</span>
                                                        </a>
                                                        <ul class="mb-2 ml-[1.875rem] mt-1 space-y-0.5 border-l border-slate-100 pl-3">
                                                            @foreach ($column['items'] as $item)
                                                                <li><a href="{{ $item['url'] }}" @class(['block rounded-lg px-2.5 py-1.5 text-sm transition hover:bg-slate-50 hover:text-brand-700', 'bg-brand-50 font-medium text-brand-700' => $item['url'] === $currentUrl, 'text-slate-600' => $item['url'] !== $currentUrl]) @if ($item['url'] === $currentUrl) aria-current="page" @endif>{{ $item['name'] }}</a></li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                @endforeach
                                            </div>
                                        @else
                                        <div class="grid min-h-0 gap-1 overflow-y-auto overscroll-contain p-3 {{ $menu['grid'] }}">
                                            @foreach ($menu['items'] as $item)
                                                <a href="{{ $item['url'] }}" @class(['flex gap-3 rounded-xl p-3 transition hover:bg-slate-50', 'bg-brand-50' => $item['url'] === $currentUrl]) @if ($item['url'] === $currentUrl) aria-current="page" @endif>
                                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-brand-50 text-brand-600"><x-site.icon :name="$item['icon']" class="h-5 w-5" /></span>
                                                    <span class="min-w-0">
                                                        <span class="block text-sm font-semibold text-slate-900">{{ $item['name'] }}@if (! empty($item['badge']))<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $item['badge'] }}</span>@endif</span>
                                                        <span class="mt-0.5 line-clamp-2 text-xs leading-5 text-slate-500">{{ $item['summary'] }}</span>
                                                    </span>
                                                </a>
                                            @endforeach
                                        </div>
                                        @endif
                                        <div class="shrink-0 border-t border-slate-100 bg-slate-50 px-6 py-3">
                                            <a href="{{ route($link['route']) }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800">{{ $menu['allLabel'] }} <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @else
                            <a href="{{ route($link['route']) }}" @class([
                                'rounded-full px-4 py-2 text-sm font-medium transition-colors',
                                'bg-brand-50 text-brand-700' => request()->routeIs($link['route']),
                                'text-slate-600 hover:bg-slate-100 hover:text-slate-900' => ! request()->routeIs($link['route']),
                            ]) @if (request()->routeIs($link['route'])) aria-current="page" @endif>{{ $link['label'] }}</a>
                        @endif
                    @endforeach
                </div>

                <div class="hidden items-center gap-3 lg:flex">
                    @auth
                        <a href="{{ url('/') }}" class="inline-flex items-center gap-2 rounded-full bg-brand-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-brand-700">Open dashboard <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                    @else
                        <a href="{{ route('login') }}" class="rounded-full px-4 py-2 text-sm font-semibold text-slate-700 transition hover:text-brand-700">Log in</a>
                        <a href="{{ route('site.pricing') }}" class="inline-flex items-center gap-2 rounded-full bg-accent-500 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-accent-500/30 transition hover:-translate-y-0.5 hover:bg-accent-600">Get started <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                    @endauth
                </div>

                <button type="button" data-menu-toggle class="-mr-2 inline-flex h-10 w-10 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 lg:hidden" aria-expanded="false" aria-controls="site-mobile-menu" aria-label="Open menu">
                    <x-site.icon name="menu" data-icon-open />
                    <x-site.icon name="close" class="hidden h-6 w-6" data-icon-close />
                </button>
            </nav>

            <div id="site-mobile-menu" data-menu class="hidden border-t border-slate-100 bg-white px-4 pb-6 pt-2 lg:hidden">
                @foreach ($links as $link)
                    @if ($menu = $menus[$link['route']] ?? null)
                        <div class="group" data-submenu>
                            <div class="flex items-center">
                                <a href="{{ route($link['route']) }}" class="block flex-1 rounded-lg px-3 py-3 text-base font-medium text-slate-700 hover:bg-slate-50">{{ $link['label'] }}</a>
                                <button type="button" data-submenu-toggle class="rounded-lg p-3 text-slate-500 hover:bg-slate-50" aria-expanded="false" aria-controls="{{ $menu['mobileId'] }}" aria-label="{{ $menu['toggleLabel'] }}">{!! $chevron !!}</button>
                            </div>
                            <div id="{{ $menu['mobileId'] }}" class="hidden pb-2 pl-3 group-data-[open]:block">
                                @foreach ($menu['columns'] ?? [] as $column)
                                    <a href="{{ $column['url'] }}" class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold text-slate-800 hover:bg-slate-50">
                                        <x-site.icon :name="$column['icon']" class="h-5 w-5 text-brand-600" />
                                        <span>{{ $column['name'] }}@if ($column['badge'])<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $column['badge'] }}</span>@endif</span>
                                    </a>
                                    @foreach ($column['items'] as $item)
                                        <a href="{{ $item['url'] }}" class="block rounded-lg py-2 pl-11 pr-3 text-sm text-slate-600 hover:bg-slate-50">{{ $item['name'] }}</a>
                                    @endforeach
                                @endforeach
                                @foreach ($menu['items'] ?? [] as $item)
                                    <a href="{{ $item['url'] }}" class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-medium text-slate-600 hover:bg-slate-50">
                                        <x-site.icon :name="$item['icon']" class="h-5 w-5 text-brand-600" />
                                        <span>{{ $item['name'] }}@if (! empty($item['badge']))<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $item['badge'] }}</span>@endif</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <a href="{{ route($link['route']) }}" class="block rounded-lg px-3 py-3 text-base font-medium text-slate-700 hover:bg-slate-50">{{ $link['label'] }}</a>
                    @endif
                @endforeach
                <div class="mt-4 grid grid-cols-1 gap-3">
                    @auth
                        <a href="{{ url('/') }}" class="rounded-full bg-brand-600 px-5 py-3 text-center text-sm font-semibold text-white">Open dashboard</a>
                    @else
                        <a href="{{ route('site.pricing') }}" class="rounded-full bg-accent-500 px-5 py-3 text-center text-sm font-semibold text-white">Get started</a>
                        <a href="{{ route('login') }}" class="rounded-full border border-slate-200 px-5 py-3 text-center text-sm font-semibold text-slate-700">Log in</a>
                    @endauth
                </div>
            </div>
        </header>

        <main id="main" class="overflow-x-clip">
            {{ $slot }}
        </main>

        <footer class="border-t border-slate-200 bg-slate-50">
            <div class="mx-auto grid grid-cols-1 max-w-7xl gap-10 px-4 py-14 sm:px-6 md:grid-cols-2 lg:grid-cols-6 lg:px-8">
                <div class="lg:col-span-2">
                    <img src="{{ $logo1x }}" srcset="{{ $logo1x }} 1x, {{ $logo2x }} 2x" alt="{{ $brand }}" class="h-9 w-auto" width="144" height="38" loading="lazy">
                    <p class="mt-4 max-w-sm text-sm leading-6 text-slate-600">Business management software for Pakistan — POS, inventory and accounts for kiryana stores, pharmacies, mobile shops and clothing &amp; shoe shops, wholesalers and distributors, online and Daraz sellers, salons, gyms and workshops, schools and academies, restaurants, bakeries and caterers, manufacturers, importers and agencies, and courier companies. {{ config('branding.slogan') }}</p>
                </div>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Features</h2>
                    <ul class="mt-4 space-y-3 text-sm text-slate-600">
                        @foreach (\Illuminate\Support\Arr::only($siteFeatures, ['pos', 'returns-exchange', 'stock', 'purchase-orders', 'udhaar', 'cash-balances', 'reports', 'payroll', 'multi-branch', 'whatsapp-ordering']) as $slug => $feature)
                            <li><a href="{{ route('site.feature', $slug) }}" class="hover:text-brand-700">{{ $feature['name'] }}</a></li>
                        @endforeach
                    </ul>
                </div>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Industries</h2>
                    <ul class="mt-4 space-y-3 text-sm text-slate-600">
                        @foreach ($menus['site.industries']['columns'] as $column)
                            <li><a href="{{ $column['url'] }}" class="hover:text-brand-700">{{ $column['name'] }}</a></li>
                        @endforeach
                        <li><a href="{{ route('site.industries') }}" class="hover:text-brand-700">All industries</a></li>
                    </ul>
                </div>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Product</h2>
                    <ul class="mt-4 space-y-3 text-sm text-slate-600">
                        <li><a href="{{ route('site.features') }}" class="hover:text-brand-700">Features</a></li>
                        <li><a href="{{ route('site.pricing') }}" class="hover:text-brand-700">Pricing</a></li>
                        <li><a href="{{ route('site.about') }}" class="hover:text-brand-700">About</a></li>
                        @auth
                            <li><a href="{{ url('/') }}" class="hover:text-brand-700">Open dashboard</a></li>
                        @else
                            <li><a href="{{ route('login') }}" class="hover:text-brand-700">Log in</a></li>
                        @endauth
                    </ul>
                </div>
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Get in touch</h2>
                    <ul class="mt-4 space-y-3 text-sm text-slate-600">
                        <li><a href="https://wa.me/{{ $contact['whatsapp'] }}" class="hover:text-brand-700" rel="noopener">WhatsApp us</a></li>
                        @foreach ($contact['whatsapp_numbers'] ?? [] as $number)
                            <li><a href="https://wa.me/{{ preg_replace('/\D/', '', $number) }}" class="hover:text-brand-700" rel="noopener">{{ $number }}</a></li>
                        @endforeach
                        <li><a href="mailto:{{ $contact['email'] }}" class="hover:text-brand-700">{{ $contact['email'] }}</a></li>
                        <li>{{ $contact['location'] }}</li>
                    </ul>
                </div>
            </div>
            <div class="border-t border-slate-200">
                <div class="mx-auto flex max-w-7xl flex-col gap-2 px-4 py-6 text-xs text-slate-500 sm:flex-row sm:items-center sm:justify-between sm:px-6 lg:px-8">
                    <p>&copy; {{ now()->year }} {{ $brand }}. All rights reserved.
                        <a href="{{ route('site.terms') }}" class="ml-3 hover:text-brand-700">Terms</a>
                        <a href="{{ route('site.privacy') }}" class="ml-3 hover:text-brand-700">Privacy</a></p>
                    <p>Made in Pakistan, for Pakistani businesses.</p>
                </div>
            </div>
        </footer>
    </body>
</html>
