<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title') · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-4xl px-4 py-6 sm:py-10" data-shipper-portal>
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0">
                <x-shop.logo :shop="$shop" />
                <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">{{ $shop->invoiceDisplayName() }}</p>
                @if ($shipper)<p class="truncate text-lg font-extrabold text-ink">{{ $shipper->business_name ?: $shipper->name }}</p>@endif
            </div>
            @if ($login)
                <form method="POST" action="{{ route('shipper.logout', $code) }}">@csrf<button type="submit" class="rounded-full border border-line bg-surface px-4 py-2 text-sm font-semibold text-ink hover:border-line-strong">Sign out</button></form>
            @endif
        </header>
        @if ($login)
            <nav class="mt-5 flex gap-1 overflow-x-auto border-b border-line" aria-label="Your account">
                @foreach (['parcels' => 'Parcels', 'money' => 'COD & Payouts', 'invoices' => 'Invoices', 'account' => 'Account'] as $key => $label)
                    <a href="{{ route('shipper.'.$key, $code) }}" @if ($tab === $key) aria-current="page" @endif @class(['whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-semibold', 'border-link text-link' => $tab === $key, 'border-transparent text-ink-muted hover:text-ink' => $tab !== $key])>{{ $label }}</a>
                @endforeach
            </nav>
        @endif
        @if (session('done'))<div class="mt-5 rounded-xl border border-success/20 bg-success-soft px-4 py-3 text-sm font-medium text-success" role="status">{{ session('done') }}</div>@endif
        <div class="mt-6">@yield('content')</div>
        <p class="mt-10 text-center text-xs text-ink-faint">{{ config('branding.powered_by') }}</p>
    </main>
</body>
</html>
