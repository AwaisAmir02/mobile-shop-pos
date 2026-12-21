<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $manifest->number() }}</title>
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
        .signatures td { width: 33%; padding-top: 24px; border-top: 1px solid #94a3b8; font-size: 9px; color: #64748b; text-align: center; }
        .footer { margin-top: 20px; text-align: center; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    <table class="layout header">
        <tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
            <td class="text-right">
                <div class="title">Trip Manifest</div>
                <div class="meta">{{ $manifest->number() }} · {{ $manifest->sent_at->timezone('Asia/Karachi')->format('d M Y, g:i a') }}</div>
                <div class="meta"><b>{{ $manifest->fromBranch?->name }} to {{ $manifest->toBranch?->name }}</b></div>
                <div class="meta">{{ collect([$manifest->vehicle, $manifest->driver, $manifest->driver_phone])->filter()->implode(' · ') }}</div>
            </td>
        </tr>
    </table>
    <table class="items">
        <thead><tr><th>#</th><th>Bag or parcel</th><th>Going to</th><th class="text-right">Parcels</th><th style="width: 16%">Received</th></tr></thead>
        <tbody>
            @foreach ($items as $i => $item)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td><b>{{ $item->bag?->number ?? $item->consignment?->tracking_number }}</b>@if ($item->bag?->seal_number)<div class="meta">Seal {{ $item->bag->seal_number }}</div>@endif</td>
                    <td>{{ $item->bag?->toBranch?->name ?? $item->consignment?->city_name }}</td>
                    <td class="text-right">{{ $item->courier_bag_id ? ($inBags[$item->courier_bag_id] ?? 0) : 1 }}</td>
                    <td>&nbsp;</td>
                </tr>
            @endforeach
            <tr class="total-row"><td colspan="3">{{ $items->whereNotNull('courier_bag_id')->count() }} bags, {{ $items->whereNotNull('consignment_id')->count() }} loose</td><td class="text-right">{{ $manifest->parcel_count }}</td><td></td></tr>
        </tbody>
    </table>
    <table class="signatures"><tr><td>Sent by, {{ $manifest->fromBranch?->name }}</td><td>Driver</td><td>Received by, {{ $manifest->toBranch?->name }}</td></tr></table>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
