@php
    use App\Enums\OrderConfirmationStatus;
    use App\Support\Quantity;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Confirm your order from {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-md px-4 py-8 sm:py-12" data-order-confirmation>
        <x-shop.logo :shop="$shop" />
        <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">{{ $shop->invoiceDisplayName() }}</p>
        <h1 class="mt-1 text-display-sm font-extrabold text-ink">Your order {{ $number }}</h1>

        <div class="mt-5 rounded-2xl border border-line bg-surface p-5 shadow-soft sm:p-6">
            <ul class="divide-y divide-line text-sm">
                @foreach ($items as $item)
                    <li class="flex justify-between gap-3 py-2">
                        <span class="text-ink">{{ $item->product_name }}</span>
                        <span class="shrink-0 text-ink-muted">× {{ Quantity::grouped($item->quantity) }}</span>
                    </li>
                @endforeach
            </ul>
            <p class="mt-3 flex justify-between border-t border-line pt-3 text-base font-semibold text-ink">
                <span>Total</span><span>Rs {{ number_format($amount, 2) }}</span>
            </p>
        </div>

        @if ($errors->any())
            <div class="mt-5 rounded-xl border border-danger/20 bg-danger-soft px-4 py-3 text-sm font-medium text-danger" role="alert">{{ $errors->first() }}</div>
        @endif

        @if ($confirmation->status === OrderConfirmationStatus::Confirmed)
            <div class="mt-5 rounded-xl border border-success/20 bg-success-soft px-4 py-3 text-sm font-medium text-success" role="status" data-confirmation-answer="confirmed">
                Thank you! You confirmed this order. {{ $shop->invoiceDisplayName() }} will send it soon.
            </div>
        @elseif ($confirmation->status === OrderConfirmationStatus::Cancelled)
            <div class="mt-5 rounded-xl border border-line bg-surface px-4 py-3 text-sm font-medium text-ink" role="status" data-confirmation-answer="cancelled">
                You cancelled this order. {{ $shop->invoiceDisplayName() }} has been told.
            </div>
        @elseif ($closed)
            <p class="mt-6 text-sm text-ink-muted">This order is closed. Please contact the shop if you have a question.</p>
        @else
            <form method="POST" action="{{ route('order-confirmation.store', $confirmation->token) }}" class="mt-6 space-y-3" data-confirmation-form>
                @csrf
                <button type="submit" name="answer" value="confirm"
                    class="inline-flex w-full items-center justify-center rounded-full bg-sale px-6 py-3 text-base font-semibold text-sale-ink shadow-soft hover:bg-sale-hover">
                    Yes, confirm my order
                </button>
                <button type="submit" name="answer" value="cancel"
                    class="inline-flex w-full items-center justify-center rounded-full border border-line-strong bg-surface px-6 py-3 text-base font-semibold text-ink hover:bg-page">
                    No, cancel it
                </button>
            </form>
        @endif

        <x-shop.public-footer :shop="$shop" />
    </main>
</body>
</html>
