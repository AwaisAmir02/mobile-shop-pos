@extends('shipper-portal.layout')
@section('title', $parcel->tracking_number)
@section('content')
    <p class="text-sm"><a href="{{ route('shipper.parcels', $code) }}" class="font-semibold text-link">← Parcels</a></p>
    <div class="mt-3 flex flex-wrap items-center gap-3"><h1 class="text-xl font-extrabold text-ink">{{ $parcel->tracking_number }}</h1><x-ui.badge :variant="$parcel->status->badge()">{{ \App\Support\ShipperStanding::label($parcel->status) }}</x-ui.badge></div>
    <div class="mt-4 grid items-start gap-4 sm:grid-cols-2">
        <section class="rounded-2xl border border-line bg-surface p-5 shadow-soft">
            <h2 class="font-bold text-ink">Details</h2>
            <dl class="mt-3 space-y-2 text-sm">
                @foreach (array_filter([
                    'To' => $parcel->receiver_name.', '.$parcel->receiver_phone,
                    'Address' => $parcel->receiver_address.', '.$parcel->city_name,
                    'Your order' => $parcel->reference,
                    'Contents' => $parcel->contents,
                    'Weight' => $parcel->weightLabel(),
                    'Cash to collect' => (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount, 2) : 'None',
                    'Charge' => 'Rs '.number_format($parcel->status === \App\Enums\ConsignmentStatus::Returned ? (float) $parcel->charged_amount : $parcel->deliveredCharge(), 2).' before sales tax',
                    'Taken by' => $parcel->received_by,
                    'Its COD' => $parcel->shipper_payout_id !== null ? 'Paid to you' : null,
                ]) as $label => $value)
                    <div class="flex justify-between gap-4"><dt class="shrink-0 text-ink-muted">{{ $label }}</dt><dd class="text-right text-ink">{{ $value }}</dd></div>
                @endforeach
            </dl>
        </section>
        <section class="rounded-2xl border border-line bg-surface p-5 shadow-soft">
            <h2 class="font-bold text-ink">Where it has been</h2>
            <ol class="mt-3 space-y-3 text-sm" data-steps>
                @foreach (array_reverse($steps) as $step)
                    <li><span class="font-semibold text-ink">{{ $step['label'] }}</span>@if ($step['note'])<span class="block text-ink-muted">{{ $step['note'] }}</span>@endif<span class="block text-xs text-ink-faint">{{ $step['at']->timezone('Asia/Karachi')->format('d M Y, g:i A') }}</span></li>
                @endforeach
            </ol>
        </section>
    </div>
@endsection
