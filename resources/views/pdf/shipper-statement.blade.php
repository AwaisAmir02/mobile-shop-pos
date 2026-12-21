<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $sale->invoiceNumber() }}</title>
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
        table.items td { padding: 6px; border-bottom: 1px solid #e2e8f0; font-size: 10px; vertical-align: top; }
        table.items .text-right { text-align: right; }
        .text-right { text-align: right; }
        table.sums { width: 60%; margin-left: 40%; margin-top: 14px; border-collapse: collapse; }
        table.sums td { padding: 4px 6px; font-size: 11px; }
        table.sums .grand td { font-weight: bold; font-size: 13px; border-top: 2px solid #0033a9; }
        .footer { margin-top: 24px; text-align: center; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    <table class="layout header">
        <tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
            <td class="text-right">
                <div class="title">Parcel Statement</div>
                <div class="meta">Invoice {{ $sale->invoiceNumber() }} · {{ $sale->created_at->format('d M Y') }}</div>
            </td>
        </tr>
    </table>
    <b>{{ $shipper->business_name ?: $shipper->name }}</b>@if ($shipper->phone)<div class="meta">{{ $shipper->phone }}</div>@endif
    @if ($days->isNotEmpty())
        <p class="meta">{{ number_format($count) }} parcels, added up by the day each was charged. Every one of them is in the CSV file of this invoice.</p>
        <table class="items">
            <thead><tr><th>Day</th><th class="text-right">Parcels</th><th class="text-right">Weight</th><th class="text-right">Charge</th></tr></thead>
            <tbody>
                @foreach ($days as $row)
                    <tr><td>{{ \Carbon\Carbon::parse($row->day)->format('d M Y') }}</td><td class="text-right">{{ number_format($row->parcels) }}</td><td class="text-right">{{ \App\Models\Consignment::kilos((int) $row->grams) }}</td><td class="text-right">{{ number_format((float) $row->charges, 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
    <table class="items">
        <thead><tr><th>Parcel</th><th>For</th><th>Done</th><th class="text-right">Weight</th><th class="text-right">Charge</th></tr></thead>
        <tbody>
            @foreach ($parcels as $parcel)
                <tr>
                    <td>{{ $parcel->tracking_number }}@if ($parcel->reference)<div class="meta">Order {{ $parcel->reference }}</div>@endif</td>
                    <td>{{ $parcel->receiver_name }}, {{ $parcel->city_name }}</td>
                    <td>{{ $parcel->status->label() }}<div class="meta">{{ $parcel->charged_on->format('d M Y') }}</div></td>
                    <td class="text-right">{{ \App\Models\Consignment::kilos($parcel->charged_grams) }}</td>
                    <td class="text-right">{{ number_format((float) $parcel->charged_amount, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @endif
    <table class="sums">
        <tr><td>{{ number_format($count) }} {{ $count === 1 ? 'parcel' : 'parcels' }}</td><td class="text-right">Rs {{ number_format($charges, 2) }}</td></tr>
        @if (($tax = round((float) $sale->total - $charges, 2)) > 0)<tr><td>Sales tax</td><td class="text-right">Rs {{ number_format($tax, 2) }}</td></tr>@endif
        <tr class="grand"><td>Invoice total</td><td class="text-right">Rs {{ number_format((float) $sale->total, 2) }}</td></tr>
        @if ($sale->amountDue() < (float) $sale->total)<tr><td>Still to pay</td><td class="text-right">Rs {{ number_format($sale->amountDue(), 2) }}</td></tr>@endif
    </table>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
