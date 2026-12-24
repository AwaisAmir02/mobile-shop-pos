<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Fee vouchers</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 18px 22px; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #1e293b; font-size: 10.5px; margin: 0; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }
        .powered-by { margin-top: 6px; text-align: center; font-size: 8px; color: #cbd5e1; }
        .copy { height: 520px; overflow: hidden; padding: 6px 2px; }
        .cut { border-top: 1px dashed #94a3b8; margin: 6px 0; text-align: center; font-size: 8px; color: #94a3b8; }
        .head { border-bottom: 2px solid #0033a9; padding-bottom: 6px; margin-bottom: 8px; }
        .head table { width: 100%; border-collapse: collapse; }
        .shop-name { font-size: 15px; font-weight: bold; color: #022157; }
        .copy-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #0033a9; text-align: right; }
        .meta { font-size: 9.5px; color: #475569; }
        .meta b { color: #1e293b; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 6px; }
        table.lines th { text-align: left; font-size: 8.5px; text-transform: uppercase; color: #64748b; border-bottom: 1px solid #cbd5e1; padding: 3px 0; }
        table.lines td { padding: 3px 0; border-bottom: 1px solid #eef2f7; }
        table.lines .amount { text-align: right; white-space: nowrap; }
        .student { font-weight: bold; padding-top: 6px !important; color: #022157; }
        table.totals { width: 55%; margin-left: 45%; border-collapse: collapse; margin-top: 6px; }
        table.totals td { padding: 2px 0; }
        table.totals .amount { text-align: right; white-space: nowrap; }
        .payable td { font-size: 14px; font-weight: bold; border-top: 2px solid #0033a9; padding-top: 5px; }
        .note { font-size: 8.5px; color: #64748b; margin-top: 6px; }
        .bank { margin-top: 6px; padding: 4px 6px; border: 1px solid #cbd5e1; font-size: 9.5px; }
        .bank b { color: #022157; }
        .qr { float: right; text-align: center; font-size: 8px; color: #64748b; margin-left: 10px; }
    </style>
</head>
<body>
@foreach ($pages as $p)
<div class="page">
@foreach (['Parent copy', 'School copy'] as $copy)
@if (! $loop->first)
<div class="cut">cut here</div>
@endif
<div class="copy">
    <div class="head">
        <table><tr>
            <td>@include('pdf.partials.branded-shop-name', ['shop' => $shop])<div class="meta">{{ $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div></td>
            <td class="copy-label">Fee voucher · {{ $copy }}</td>
        </tr></table>
    </div>
    @if ($copy === 'Parent copy')
    <div class="qr"><img src="{{ $p['qr'] }}" width="78" height="78" alt=""><br>Scan to see &amp; pay</div>
    @endif
    <div class="meta"><b>{{ $p['voucher']->number() }}</b> · {{ $p['voucher']->periodLabel() }} · Issued {{ $p['voucher']->issued_on->format('d M Y') }} · <b>Due {{ $p['voucher']->due_on->format('d M Y') }}</b></div>
    <div class="meta">Family: <b>{{ $p['family']->name }}</b>{{ $p['family']->phone ? ' · '.$p['family']->phone : '' }}</div>
    @if ($p['challan'])
    <div class="bank">Challan no. <b>{{ $p['challan'] }}</b>@if ($shop->fee_bank_account_no) · Pay at {{ $shop->fee_bank_name ?: 'the bank' }} into <b>{{
        $shop->fee_bank_account_no }}</b>{{ $shop->fee_bank_account_title ? ' ('.$shop->fee_bank_account_title.')' : '' }}@endif{{
        $shop->fee_challan_prefix ? ' · or pay by 1Bill with the challan no.' : '' }}</div>
    @endif

    <table class="lines">
        <thead><tr><th>Fee</th><th class="amount">Amount</th><th class="amount">Off</th><th class="amount">Total</th></tr></thead>
        <tbody>
        @foreach ($p['groups'] as $group)
            <tr><td colspan="4" class="student">{{ $group['student'] ? $group['student']->name.' · '.$group['student']->classLabel().' · '.$group['student']->admission_no : 'Family charges' }}</td></tr>
            @foreach ($group['lines'] as $line)
            <tr>
                <td>{{ $line->product_name }}</td>
                <td class="amount">{{ number_format((float) $line->unit_price, 0) }}</td>
                <td class="amount">{{ (float) $line->discount_amount > 0 ? number_format((float) $line->discount_amount, 0) : '' }}</td>
                <td class="amount">{{ number_format((float) $line->line_total, 0) }}</td>
            </tr>
            @endforeach
        @endforeach
        </tbody>
    </table>

    <table class="totals">
        @if ($p['discount'] > 0)
        <tr><td>Concession</td><td class="amount">- Rs {{ number_format($p['discount'], 0) }}</td></tr>
        @endif
        <tr><td>This voucher</td><td class="amount">Rs {{ number_format($p['total'], 0) }}</td></tr>
        @if ($p['paid'] > 0)
        <tr><td>Paid on it</td><td class="amount">- Rs {{ number_format($p['paid'], 0) }}</td></tr>
        @endif
        @if (abs($p['previous']) >= 0.01)
        <tr><td>{{ $p['previous'] > 0 ? 'Previous dues' : 'Advance with the school' }}</td><td class="amount">{{ $p['previous'] > 0 ? '' : '- ' }}Rs {{ number_format(abs($p['previous']), 0) }}</td></tr>
        @endif
        <tr class="payable"><td>Total payable</td><td class="amount">Rs {{ number_format($p['payable'], 0) }}</td></tr>
    </table>

    <div class="note">
        Please pay by {{ $p['voucher']->due_on->format('d M Y') }}.{{ $p['fine'] > 0 ? ' After that a late fine of Rs '.number_format($p['fine'], 0).' is added to the next voucher.' : '' }}
        Received by: ____________________ Date: ____________
    </div>
</div>
@endforeach
<div class="powered-by">{{ config('branding.powered_by') }}</div>
</div>
@endforeach
</body>
</html>
