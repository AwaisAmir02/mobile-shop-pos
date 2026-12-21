@extends('shipper-portal.layout')
@section('title', 'COD & Payouts')
@section('content')
    <div class="grid gap-3 sm:grid-cols-3" data-cod-standing>
        @foreach (['Ready to be paid to you' => $standing['ready'], 'Collected, not at the office yet' => $standing['coming'], 'Still to collect' => $standing['out']] as $label => $amount)
            <div class="rounded-2xl border border-line bg-surface p-5 shadow-soft"><p class="text-sm text-ink-muted">{{ $label }}</p><p class="mt-1 text-xl font-extrabold tabular-nums text-ink">Rs {{ number_format($amount, 2) }}</p></div>
        @endforeach
    </div>
    <p class="mt-2 text-xs text-ink-faint">The full cash of each parcel, before charges and any tax withheld.</p>

    <h2 class="mt-8 text-lg font-bold text-ink">Payouts</h2>
    @if ($payouts->isEmpty())
        <p class="mt-3 rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">Nothing paid yet.</p>
    @else
        <ul class="mt-3 divide-y divide-line rounded-2xl border border-line bg-surface shadow-soft" data-payouts>
            @foreach ($payouts as $payout)
                <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5">
                    <span class="text-sm"><span class="font-semibold text-ink">{{ $payout->number() }}</span>@if ($payout->isCancelled()) <x-ui.badge variant="danger">Cancelled</x-ui.badge>@endif<span class="block text-ink-muted">{{ $payout->payout_date->format('d M Y') }}{{ $payout->reference ? ', reference '.$payout->reference : '' }}</span></span>
                    <span class="flex items-center gap-4 text-sm"><span class="font-bold tabular-nums text-ink">Rs {{ number_format((float) $payout->net_amount, 2) }}</span><a href="{{ route('shipper.payout', [$code, $payout->id]) }}" class="font-semibold text-link">Statement</a><a href="{{ route('shipper.payout', [$code, $payout->id, 'as' => 'csv']) }}" class="font-semibold text-link">CSV</a></span>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $payouts->links() }}</div>
    @endif
@endsection
