<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $payout->number() }}</title>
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
        .cancelled { color: #b91c1c; font-weight: bold; font-size: 13px; text-align: center; margin: 8px 0; }
        .footer { margin-top: 24px; text-align: center; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    <table class="layout header">
        <tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
            <td class="text-right">
                <div class="title">COD Payout</div>
                <div class="meta">{{ $payout->number() }} · {{ $payout->payout_date->format('d M Y') }}</div>
            </td>
        </tr>
    </table>
    @if ($payout->isCancelled())<div class="cancelled">CANCELLED</div>@endif
    @php($shipper = $payout->customer)
    <table class="layout">
        <tr>
            <td><b>Paid to</b><br>{{ $shipper->business_name ?: $shipper->name }}@if ($shipper->phone)<br>{{ $shipper->phone }}@endif</td>
            <td class="text-right">
                @if ((float) $payout->net_amount > 0){{ $payout->shopAccount ? 'From '.$payout->shopAccount->name : 'In cash' }}@endif
                @if ($into = \App\Models\ShipperAccount::of($shipper)->payout_details)<br>Into {{ $into }}@endif
                @if ($payout->reference)<br>Reference {{ $payout->reference }}@endif
            </td>
        </tr>
    </table>
    @if ($days->isNotEmpty())
        <p class="meta">{{ number_format($days->sum('parcels')) }} parcels, added up by the day each was delivered or returned. Every one of them is in the CSV file of this payout.</p>
        <table class="items">
            <thead><tr><th>Done</th><th class="text-right">Parcels</th><th class="text-right">COD</th>@if ((float) $payout->tax_withheld > 0)<th class="text-right">Tax withheld</th>@endif<th class="text-right">Charge</th></tr></thead>
            <tbody>
                @foreach ($days as $row)
                    <tr><td>{{ $row->day ? \Carbon\Carbon::parse($row->day)->format('d M Y') : '' }}</td><td class="text-right">{{ number_format($row->parcels) }}</td><td class="text-right">{{ number_format((float) $row->cod, 2) }}</td>@if ((float) $payout->tax_withheld > 0)<td class="text-right">{{ number_format((float) $row->tax, 2) }}</td>@endif<td class="text-right">{{ number_format((float) $row->charge, 2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @else
    <table class="items">
        <thead><tr><th>Parcel</th><th>For</th><th>Done</th><th class="text-right">COD</th>@if ((float) $payout->tax_withheld > 0)<th class="text-right">Tax withheld</th>@endif<th class="text-right">Charge</th></tr></thead>
        <tbody>
            @foreach ($items as $item)
                @php($parcel = $item->consignment)
                <tr>
                    <td>{{ $parcel->tracking_number }}@if ($parcel->reference)<div class="meta">Order {{ $parcel->reference }}</div>@endif</td>
                    <td>{{ $parcel->receiver_name }}, {{ $parcel->city_name }}</td>
                    <td>{{ $parcel->status->label() }}<div class="meta">{{ ($parcel->delivered_at ?? $parcel->returned_at)?->timezone('Asia/Karachi')->format('d M Y') }}</div></td>
                    <td class="text-right">{{ number_format((float) $item->cod_amount, 2) }}</td>
                    @if ((float) $payout->tax_withheld > 0)<td class="text-right">{{ number_format((float) $item->tax_withheld, 2) }}</td>@endif
                    <td class="text-right">{{ number_format((float) $item->charge, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @endif
    <table class="sums">
        <tr><td>COD collected, {{ number_format($codCount) }} {{ $codCount === 1 ? 'parcel' : 'parcels' }}</td><td class="text-right">Rs {{ number_format((float) $payout->cod_total, 2) }}</td></tr>
        @if ((float) $payout->tax_withheld > 0)<tr><td>Tax withheld, {{ $payout->taxRateLabel() }} of the COD</td><td class="text-right">- Rs {{ number_format((float) $payout->tax_withheld, 2) }}</td></tr>@endif
        @if ((float) $payout->charges > 0)<tr><td>Courier charges{{ $payout->sale ? ', bill '.$payout->sale->invoiceNumber() : '' }}</td><td class="text-right">- Rs {{ number_format((float) $payout->charges, 2) }}</td></tr>@endif
        @if ((float) $payout->sales_tax > 0)<tr><td>Sales tax on the charges</td><td class="text-right">- Rs {{ number_format((float) $payout->sales_tax, 2) }}</td></tr>@endif
        <tr class="grand"><td>Paid to you</td><td class="text-right">Rs {{ number_format((float) $payout->net_amount, 2) }}</td></tr>
    </table>
    @if ((float) $payout->tax_withheld > 0)<p class="meta">The tax is worked out on the full COD of each parcel, before our charges, and is held to be paid over to the tax authority. Keep this statement as your record of it.</p>@endif
    @if ($payout->note)<p class="meta">{{ $payout->note }}</p>@endif
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
