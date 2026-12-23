{{--
    Frame for the public booking pages (App\Http\Controllers\BookingPageController):
    no login, and they may sit in another site's frame.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-xl px-4 pb-16 pt-6" @yield('marker')>
        <x-shop.logo :shop="$shop" />
        <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">@yield('title')</p>
        <h1 class="mt-1 text-2xl font-extrabold text-ink">{{ $shop->invoiceDisplayName() }}</h1>

        @yield('content')

        <p class="mt-4 text-sm" data-message role="status"></p>
        <x-shop.public-footer :shop="$shop" />
    </main>
    <script>
        window.hokPost = async (url, payload) => {
            const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload || {}) }).catch(() => null);
            const body = res ? await res.json().catch(() => null) : null;
            return body || { ok: false, message: 'Something went wrong. Please call the shop.' };
        };
        window.hokSay = (text, good) => {
            const box = document.querySelector('[data-message]');
            box.textContent = text;
            box.className = 'mt-4 text-sm font-medium ' + (good ? 'text-success' : 'text-danger');
        };
    </script>
    @yield('script')
</body>
</html>
