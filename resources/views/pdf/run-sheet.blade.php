<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $sheet->number() }}</title>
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
        table.items td { padding: 7px 6px; border-bottom: 1px solid #e2e8f0; font-size: 10px; vertical-align: top; }
        .text-right { text-align: right; }
        .total-row td { font-weight: bold; border-top: 2px solid #0033a9; }
        .signatures { width: 100%; margin-top: 36px; }
        .signatures td { width: 50%; padding-top: 24px; border-top: 1px solid #94a3b8; font-size: 9px; color: #64748b; text-align: center; }
        .footer { margin-top: 20px; text-align: center; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    <table class="layout header">
        <tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
            <td class="text-right">
                <div class="title">Run Sheet</div>
                <div class="meta">{{ $sheet->number() }} · {{ $sheet->run_date->format('d M Y') }}</div>
                <div class="meta">{{ collect([$sheet->rider?->name(), $sheet->rider?->vehicle])->filter()->implode(' · ') }}</div>
            </td>
        </tr>
    </table>
    <table class="items">
        <thead><tr><th>#</th><th>Parcel</th><th>Deliver to</th><th class="text-right">Collect</th><th style="width: 24%">Name and signature</th></tr></thead>
        <tbody>
            @foreach ($items as $i => $item)
                @php($parcel = $item->consignment)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $parcel->tracking_number }}@if ($parcel->pieces > 1)<div class="meta">{{ $parcel->pieces }} pieces</div>@endif</td>
                    <td>@if ($item->is_return)<b>Return to {{ $parcel->sender_name }}</b><div class="meta">{{ $parcel->sender_phone }}</div>@else<b>{{ $parcel->receiver_name }}</b><div class="meta">{{ $parcel->receiver_phone }}<br>{{ $parcel->receiver_address }}, {{ $parcel->city_name }}@if ($parcel->special_instructions)<br>{{ $parcel->special_instructions }}@endif</div>@endif</td>
                    <td class="text-right">{{ $item->is_return || (float) $parcel->cod_amount <= 0 ? 'Nothing' : 'Rs '.number_format((float) $parcel->cod_amount) }}</td>
                    <td>&nbsp;</td>
                </tr>
            @endforeach
            <tr class="total-row"><td colspan="3">{{ $items->count() }} {{ $items->count() === 1 ? 'parcel' : 'parcels' }}, cash to collect</td><td class="text-right">Rs {{ number_format($items->where('is_return', false)->sum(fn ($item) => (float) $item->consignment->cod_amount)) }}</td><td></td></tr>
        </tbody>
    </table>
    <table class="signatures"><tr><td>Given out by</td><td>Rider</td></tr></table>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
