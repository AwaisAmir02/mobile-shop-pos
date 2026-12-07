<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $transfer->reference() }}</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #1e293b; font-size: 11px; margin: 0; padding: 20px; }
        .header { border-bottom: 2px solid #0033a9; padding-bottom: 10px; margin-bottom: 12px; }
        .shop-name { font-size: 16px; font-weight: bold; color: #022157; }
        .shop-meta { font-size: 10px; color: #64748b; margin-top: 2px; }
        .title { font-size: 13px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; margin-top: 6px; }
        .meta { font-size: 10px; color: #64748b; margin-top: 2px; }
        table.layout { width: 100%; }
        table.layout td { vertical-align: top; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.items th { text-align: left; font-size: 9px; text-transform: uppercase; color: #64748b; background: #f1f5f9; padding: 5px 6px; border-bottom: 1px solid #cbd5e1; }
        table.items td { padding: 5px 6px; border-bottom: 1px solid #e2e8f0; font-size: 10px; vertical-align: top; }
        .text-right { text-align: right; }
        .label { font-size: 9px; text-transform: uppercase; color: #64748b; }
        .strong { font-weight: bold; color: #022157; }
        .batch { font-size: 9px; color: #64748b; }
        .signatures { width: 100%; margin-top: 36px; }
        .signatures td { width: 50%; padding-top: 24px; border-top: 1px solid #94a3b8; font-size: 9px; color: #64748b; text-align: center; }
        .footer { margin-top: 20px; text-align: center; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    <table class="layout header">
        <tr>
            <td>
                @include('pdf.partials.branded-shop-name', ['shop' => $shop])
                @if ($shop->phone)<div class="shop-meta">{{ $shop->phone }}</div>@endif
            </td>
            <td class="text-right">
                <div class="title">Stock Transfer</div>
                <div class="meta">{{ $transfer->reference() }} · {{ $transfer->status->label() }}</div>
                <div class="meta">Sent {{ ($transfer->sent_on ?? now())->format('d M Y') }}{{ $transfer->received_on ? ' · Received '.$transfer->received_on->format('d M Y') : '' }}</div>
            </td>
        </tr>
    </table>
    <table class="layout">
        <tr>
            <td>
                <div class="label">From</div>
                <div class="strong">{{ $transfer->fromBranch?->name }}</div>
                @if ($transfer->fromBranch?->address)<div class="meta">{{ $transfer->fromBranch->address }}</div>@endif
                @if ($transfer->sender)<div class="meta">Sent by {{ $transfer->sender->name }}</div>@endif
            </td>
            <td class="text-right">
                <div class="label">To</div>
                <div class="strong">{{ $transfer->toBranch?->name }}</div>
                @if ($transfer->toBranch?->address)<div class="meta">{{ $transfer->toBranch->address }}</div>@endif
                @if ($transfer->receiver)<div class="meta">Received by {{ $transfer->receiver->name }}</div>@endif
            </td>
        </tr>
    </table>
    <table class="items">
        <thead><tr><th>Item</th><th>Batch</th><th class="text-right">Sent</th>@if ($transfer->isReceived())<th class="text-right">Received</th>@endif</tr></thead>
        <tbody>
            @foreach ($transfer->lines as $line)
                <tr>
                    <td>{{ $line->product_name }}@if ($line->note)<div class="batch">{{ $line->note }}</div>@endif</td>
                    <td>
                        @forelse ($line->slices as $slice)
                            <div class="batch">{{ $line->unit->amount($slice->quantity) }} · {{ $slice->batch?->isOpening() ? 'opening stock' : 'stocked '.$slice->batch?->stock_date?->format('d M Y') }}{{ $slice->batch?->batch_number ? ' · '.$slice->batch->batch_number : '' }}{{ $slice->batch?->expiry_date ? ' · exp '.$slice->batch->expiry_date->format('d M Y') : '' }}</div>
                        @empty
                            <div class="batch">Picked when sent</div>
                        @endforelse
                    </td>
                    <td class="text-right">{{ $line->quantityLabel() }}</td>
                    @if ($transfer->isReceived())<td class="text-right">{{ $line->unit->amount($line->quantity_received ?? 0) }}</td>@endif
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($transfer->note)<p class="meta">{{ $transfer->note }}</p>@endif
    <p class="meta">Check the goods against this note on arrival. Anything short is written down when the transfer is received.</p>
    <table class="signatures"><tr><td>Sent by (name, signature)</td><td>Received by (name, signature)</td></tr></table>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
