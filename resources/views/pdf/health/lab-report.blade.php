<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $order->test_name }} {{ $order->number() }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>{{ $order->test_name }}</h1>
    <div class="muted">{{ $order->number() }}{{ $order->outsourced_to ? ' · Tested at '.$order->outsourced_to : '' }}</div>

    @if ($order->results->isNotEmpty())
        <table class="lines" style="margin-top: 8px">
            <thead><tr><th style="width: 36%">Test</th><th style="width: 20%">Result</th><th style="width: 14%">Unit</th><th>Reference range</th></tr></thead>
            <tbody>
            @foreach ($order->results as $result)
                <tr>
                    <td>{{ $result->name }}</td>
                    <td @class(['flag' => $result->flag?->isOut()])>{{ $result->value ?? '—' }}{{ $result->flag?->isOut() ? ' '.$result->flag->label() : '' }}</td>
                    <td>{{ $result->unit }}</td>
                    <td>{{ $result->rangeLabel() }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if ($order->result_note)
        <h2>{{ $order->kind === \App\Enums\LabKind::Radiology ? 'Report' : 'Comments' }}</h2>
        <div class="box">{{ $order->result_note }}</div>
    @endif

    @if ($order->attachment_path)
        <p class="muted">The outside report ({{ $order->attachment_name }}) is kept with this test at the clinic.</p>
    @endif

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>{{ $a->field }} amended {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} by {{ $a->user?->name }}: was {{ $a->before ?? 'blank' }}. {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <div class="sign"><span>{{ $signer ?? 'Reported by' }}{{ $order->signed_at ? ' · '.$order->signed_at->timezone('Asia/Karachi')->format('d M Y g:i A') : ' · not reported yet' }}</span></div>
    <div class="foot">Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
