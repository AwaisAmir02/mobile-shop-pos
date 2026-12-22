@extends('client-portal.layout')
@section('title', 'Invoices')
@section('content')
    @if ($invoices->isEmpty())
        <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">No invoices yet. Each one shows here once {{ $shop->invoiceDisplayName() }} makes it.</p>
    @else
        <ul class="divide-y divide-line rounded-2xl border border-line bg-surface shadow-soft" data-invoices>
            @foreach ($invoices as $sale)
                @php
                    $due = $sale->amountDue();
                    $foreign = $sale->currency;
                    $total = $foreign ? $foreign->format($sale->foreign_total) : 'Rs '.number_format((float) $sale->total, 2);
                    $toPay = $foreign ? $foreign->format(\App\Actions\ForeignPayments::foreignDue($sale)) : 'Rs '.number_format($due, 2);
                @endphp
                <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5">
                    <span class="text-sm"><span class="font-semibold text-ink">{{ $sale->invoiceNumber() }}</span><span class="block text-ink-muted">{{ $sale->created_at->copy()->timezone('Asia/Karachi')->format('d M Y') }}, {{ $total }}</span></span>
                    <span class="flex items-center gap-4 text-sm">@if ($due > 0)<span class="font-bold tabular-nums text-ink">{{ $toPay }} to pay</span>@else<x-ui.badge variant="success">Paid</x-ui.badge>@endif<a href="{{ route('client.invoice', [$code, $sale->id]) }}" class="font-semibold text-link">PDF</a></span>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $invoices->links() }}</div>
    @endif
@endsection
