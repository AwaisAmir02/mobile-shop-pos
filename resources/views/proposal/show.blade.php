<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $proposal->title }} · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet" />
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-2xl px-4 py-8 sm:py-12" data-proposal>
        <x-shop.logo :shop="$shop" />
        <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">{{ $shop->invoiceDisplayName() }}</p>
        <h1 class="mt-1 break-words text-display-sm font-extrabold text-ink">{{ $proposal->title }}</h1>
        <p class="mt-1 text-sm text-ink-faint">Proposal {{ $proposal->reference() }} for {{ $proposal->clientLabel() }}</p>

        @if ($proposal->status === \App\Enums\ProposalStatus::Withdrawn)
            {{-- Taken back, so what it offered isn't shown any more. --}}
            <div class="mt-6 rounded-2xl border border-line bg-surface p-5 text-sm text-ink-muted shadow-soft" data-proposal-withdrawn>This proposal was withdrawn. Contact {{ $shop->invoiceDisplayName() }} if you were expecting it.</div>
        @else
            @if ($proposal->status === \App\Enums\ProposalStatus::Accepted)
                <div class="mt-6 rounded-xl border border-success/20 bg-success-soft px-4 py-3 text-sm font-medium text-success" role="status" data-proposal-accepted>Accepted by {{ $proposal->accepted_name }} on {{ $proposal->accepted_on->format('d M Y') }}.</div>
            @elseif ($proposal->isExpired())
                <div class="mt-6 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm font-medium text-warning" role="status" data-proposal-expired>This proposal was open until {{ $proposal->valid_until->format('d M Y') }}. Contact {{ $shop->invoiceDisplayName() }} for a new date.</div>
            @endif

            @if ($errors->any())
                <div class="mt-6 rounded-xl border border-danger/20 bg-danger-soft px-4 py-3 text-sm font-medium text-danger" role="alert">{{ $errors->first() }}</div>
            @endif

            @if ($proposal->intro)
                <p class="mt-6 whitespace-pre-line break-words text-base text-ink">{{ $proposal->intro }}</p>
            @endif

            <div class="mt-6 space-y-4">
                @foreach ($proposal->sections as $section)
                    <section class="rounded-2xl border border-line bg-surface p-5 shadow-soft">
                        <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                            <h2 class="min-w-0 break-words text-lg font-bold text-ink">{{ $section->title }}</h2>
                            @if ($section->amount !== null)
                                <p class="font-bold tabular-nums text-ink">{{ $proposal->money($section->amount) }}</p>
                            @endif
                        </div>
                        @if ($section->body)
                            <p class="mt-2 whitespace-pre-line break-words text-sm text-ink-muted">{{ $section->body }}</p>
                        @endif
                    </section>
                @endforeach
            </div>

            <dl class="mt-4 space-y-2 rounded-2xl border border-line bg-surface p-5 text-sm shadow-soft">
                <div class="flex justify-between gap-4 text-base"><dt class="font-bold text-ink">Total</dt><dd class="font-extrabold tabular-nums text-ink" data-proposal-total>{{ $proposal->money($proposal->total()) }}</dd></div>
                @if ($tax['tax_amount'] > 0)
                    <div class="flex justify-between gap-4 text-ink-muted"><dt>{{ $tax['tax_inclusive'] ? 'Includes' : 'Plus' }} {{ lcfirst(\App\Support\SalesTax::label($shop, $tax['tax_rate'], false)) }}, at today’s rate</dt><dd class="tabular-nums">{{ $proposal->money($tax['tax_amount']) }}</dd></div>
                @endif
                @if ($proposal->due_on)
                    <div class="flex justify-between gap-4 text-ink-muted"><dt>Work due by</dt><dd>{{ $proposal->due_on->format('d M Y') }}</dd></div>
                @endif
                @if ($proposal->valid_until && $proposal->isOpen())
                    <div class="flex justify-between gap-4 text-ink-muted"><dt>Open until</dt><dd>{{ $proposal->valid_until->format('d M Y') }}</dd></div>
                @endif
            </dl>

            @if ($proposal->terms)
                <h2 class="mt-6 text-sm font-bold text-ink">Terms</h2>
                <p class="mt-1 whitespace-pre-line break-words text-sm text-ink-muted">{{ $proposal->terms }}</p>
            @endif

            @if ($proposal->isOpen() && ! $proposal->isExpired())
                <form method="POST" action="{{ route('proposal.accept', $proposal->token) }}" class="mt-8 space-y-4 rounded-2xl border border-line bg-surface p-5 shadow-soft sm:p-6 print:hidden" data-proposal-accept>
                    <h2 class="text-lg font-bold text-ink">Accept this proposal</h2>
                    <label class="block text-sm font-medium text-ink-muted">
                        Your full name
                        <input type="text" name="name" maxlength="120" value="{{ old('name') }}" autocomplete="name" required class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface py-2.5 text-base text-ink focus:border-link focus:ring-link">
                    </label>
                    <label class="flex items-start gap-2 text-sm text-ink">
                        <input type="checkbox" name="agree" value="1" required class="mt-0.5 rounded border-line-strong text-primary focus:ring-link">
                        <span>I have read this proposal and accept it{{ $proposal->client_business ? ' for '.$proposal->client_business : '' }}.</span>
                    </label>
                    <p class="text-xs text-ink-faint">Date: {{ \Illuminate\Support\Carbon::parse(\App\Support\BatchExpiry::today())->format('d M Y') }}. Your name, the date and time, and the internet address you accept from are kept as the record of your agreement.</p>
                    @csrf
                    <input type="hidden" name="version" value="{{ $proposal->version() }}">
                    <button type="submit" class="inline-flex w-full items-center justify-center rounded-full bg-sale px-6 py-3 text-base font-semibold text-sale-ink shadow-soft hover:bg-sale-hover">Accept</button>
                </form>
            @endif
        @endif

        <x-shop.public-footer :shop="$shop" />
    </main>
</body>
</html>
