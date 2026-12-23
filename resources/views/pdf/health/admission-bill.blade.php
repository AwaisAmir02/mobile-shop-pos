<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Bill {{ $admission->admission_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>{{ $admission->isOpen() ? 'Interim bill' : 'Final bill' }} · {{ $admission->admission_no }}</h1>
    <div class="muted">Admitted {{ $admission->admitted_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}{{ $admission->discharged_at ? ' · Discharged '.$admission->discharged_at->timezone('Asia/Karachi')->format('d M Y g:i A') : '' }} · Payer: {{ $payer?->name }}</div>

    <table class="lines" style="margin-top: 8px">
        <thead><tr><th style="width: 14%">Date</th><th>Item</th><th style="width: 8%" class="r">Qty</th><th style="width: 16%" class="r">Amount</th></tr></thead>
        <tbody>
        @foreach ($bill['sales'] as $sale)
            @foreach ($sale->items as $item)
                <tr>
                    <td>{{ $sale->created_at->timezone('Asia/Karachi')->format('d M') }}</td>
                    <td>{{ $item->product_name }}</td>
                    <td class="r">{{ rtrim(rtrim((string) $item->quantity, '0'), '.') }}</td>
                    <td class="r">{{ number_format((float) $item->line_total, 2) }}</td>
                </tr>
            @endforeach
        @endforeach
        @foreach ($pendingRoom as $room)
            <tr>
                <td>So far</td>
                <td>Room charges · {{ $room['label'] }}</td>
                <td class="r">{{ $room['days'] }}</td>
                <td class="r">{{ number_format($room['days'] * $room['rate'], 2) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="lines" style="width: 45%; margin: 10px 0 0 auto">
        <tr><td>Total</td><td class="r"><strong>Rs {{ number_format($bill['charges'] + $bill['room'], 2) }}</strong></td></tr>
        <tr><td>Paid (advance included)</td><td class="r">Rs {{ number_format($bill['paid'], 2) }}</td></tr>
        <tr><td>Balance</td><td class="r"><strong>Rs {{ number_format($bill['balance'], 2) }}</strong></td></tr>
        @if ($bill['held'] > 0)
            <tr><td>Advance not used yet</td><td class="r">Rs {{ number_format($bill['held'], 2) }}</td></tr>
        @endif
    </table>
    <div class="foot">Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
