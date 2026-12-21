@extends('shipper-portal.layout')
@section('title', 'Parcels')
@php($words = \App\Support\ShipperStanding::label(...))
@section('content')
    <form method="GET" action="{{ route('shipper.parcels', $code) }}" class="flex flex-wrap items-end gap-3" data-parcel-filter>
        <label class="w-full min-w-0 text-sm sm:w-auto sm:flex-1 font-medium text-ink-muted">Find a parcel
            <input type="search" name="q" value="{{ $search }}" placeholder="Tracking number, your order number or name" class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
        </label>
        <label class="min-w-0 flex-1 text-sm font-medium text-ink-muted sm:flex-none">Status
            <select name="status" class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="">All ({{ number_format($counts->sum()) }})</option>
                @foreach (\App\Enums\ConsignmentStatus::cases() as $case)
                    @if (($counts[$case->value] ?? 0) > 0)<option value="{{ $case->value }}" @selected($status === $case)>{{ $words($case) }} ({{ number_format($counts[$case->value]) }})</option>@endif
                @endforeach
            </select>
        </label>
        <button type="submit" class="rounded-full border border-line-strong bg-surface px-5 py-2.5 text-sm font-semibold text-ink hover:border-link">Show</button>
    </form>

    @if ($parcels->isEmpty())
        <p class="mt-6 rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">{{ $search !== '' || $status ? 'No parcel matches.' : 'No parcels yet. Each one shows here once '.$shop->invoiceDisplayName().' books it.' }}</p>
    @else
        <ul class="mt-5 divide-y divide-line rounded-2xl border border-line bg-surface shadow-soft" data-parcels>
            @foreach ($parcels as $parcel)
                <li><a href="{{ route('shipper.parcel', [$code, $parcel->tracking_number]) }}" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-5 py-3.5 hover:bg-surface-sunken/60">
                    <span class="min-w-0"><span class="font-semibold text-link">{{ $parcel->tracking_number }}</span>@if ($parcel->reference)<span class="text-sm text-ink-faint"> · {{ $parcel->reference }}</span>@endif<span class="block truncate text-sm text-ink-muted">{{ $parcel->receiver_name }}, {{ $parcel->city_name }}</span></span>
                    <span class="text-sm sm:text-right"><x-ui.badge :variant="$parcel->status->badge()">{{ $words($parcel->status) }}</x-ui.badge><span class="mt-1 block tabular-nums text-ink-muted">{{ (float) $parcel->cod_amount > 0 ? 'COD Rs '.number_format((float) $parcel->cod_amount) : 'No COD' }}</span></span>
                </a></li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $parcels->links() }}</div>
    @endif
@endsection
