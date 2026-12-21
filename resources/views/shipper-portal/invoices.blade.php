@extends('shipper-portal.layout')
@section('title', 'Invoices')
@section('content')
    @if ($invoices->isEmpty())
        <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">No invoices. Charges taken off your COD are on each payout's statement instead.</p>
    @else
        <ul class="divide-y divide-line rounded-2xl border border-line bg-surface shadow-soft" data-invoices>
            @foreach ($invoices as $sale)
                @php($due = $sale->amountDue())
                <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5">
                    <span class="text-sm"><span class="font-semibold text-ink">{{ $sale->invoiceNumber() }}</span><span class="block text-ink-muted">{{ $sale->created_at->format('d M Y') }}, Rs {{ number_format((float) $sale->total, 2) }}</span></span>
                    <span class="flex items-center gap-4 text-sm">@if ($due > 0)<span class="font-bold tabular-nums text-ink">Rs {{ number_format($due, 2) }} to pay</span>@else<x-ui.badge variant="success">Paid</x-ui.badge>@endif<a href="{{ route('shipper.invoice', [$code, $sale->id]) }}" class="font-semibold text-link">Parcel list</a><a href="{{ route('shipper.invoice', [$code, $sale->id, 'as' => 'csv']) }}" class="font-semibold text-link">CSV</a></span>
                </li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $invoices->links() }}</div>
    @endif
@endsection
