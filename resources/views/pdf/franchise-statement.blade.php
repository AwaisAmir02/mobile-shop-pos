<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Franchise Statement</title>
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
    @php($money = fn (float $value) => ($value < 0 ? '- ' : '').'Rs '.number_format(abs($value), 2))
    <table class="layout header">
        <tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])</td>
            <td class="text-right">
                <div class="title">Franchise Statement</div>
                <div class="meta">{{ \Carbon\Carbon::parse($from)->format('d M Y') }} to {{ \Carbon\Carbon::parse($to)->format('d M Y') }}</div>
            </td>
        </tr>
    </table>
    <b>{{ $franchise->branch->name }}</b><div class="meta">{{ $franchise->owner_name }}{{ $franchise->owner_phone ? ', '.$franchise->owner_phone : '' }}</div><div class="meta">Terms now: {{ $franchise->termsLabel() }}</div>
    <table class="items">
        <thead><tr><th>Date</th><th>What</th><th>Parcel</th><th class="text-right">Charge, no COD fee</th><th class="text-right">Amount</th></tr></thead>
        <tbody>
            <tr><td></td><td colspan="3">Brought forward</td><td class="text-right">{{ $money($opening) }}</td></tr>
            @foreach ($days as $row)
                <tr>
                    <td>{{ \Carbon\Carbon::parse($row->entry_date)->format('d M Y') }}</td>
                    <td>{{ \App\Enums\FranchiseEntryType::from($row->type)->label() }}</td>
                    <td>{{ number_format($row->parcels) }} {{ (int) $row->parcels === 1 ? 'parcel' : 'parcels' }}</td>
                    <td class="text-right">{{ number_format((float) $row->base, 2) }}</td>
                    <td class="text-right">{{ $money((float) $row->amount) }}</td>
                </tr>
            @endforeach
            @foreach ($entries as $entry)
                <tr>
                    <td>{{ $entry->entry_date->format('d M Y') }}</td>
                    <td>{{ $entry->type->label() }}@if ($entry->note)<div class="meta">{{ $entry->note }}</div>@endif</td>
                    <td>{{ $entry->consignment ? $entry->consignment->tracking_number.', '.$entry->consignment->city_name : '' }}</td>
                    <td class="text-right">{{ $entry->base_amount !== null ? number_format((float) $entry->base_amount, 2) : '' }}</td>
                    <td class="text-right">{{ $money((float) $entry->amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($days->isNotEmpty())<p class="meta">Shares are added up by day. Every parcel is in the CSV file of this period.</p>@endif
    <table class="sums">
        @foreach (\App\Enums\FranchiseEntryType::cases() as $type)
            @if (isset($totals[$type->value]))<tr><td>{{ $type->label() }}</td><td class="text-right">{{ $money($totals[$type->value]) }}</td></tr>@endif
        @endforeach
        <tr class="grand"><td>{{ $closing < 0 ? 'Paid ahead' : 'Still owed' }}</td><td class="text-right">{{ $money(abs($closing)) }}</td></tr>
    </table>
    <p class="meta">Shares are a percent of the delivery charge and fuel, without the COD fee or sales tax. For a returned parcel, of its return charge.</p>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
