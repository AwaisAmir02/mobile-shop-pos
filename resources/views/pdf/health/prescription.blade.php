<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Prescription {{ $prescription->number() }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    @if ($patient->allergies)
        <p><span class="k">Allergies</span> <strong>{{ $patient->allergies }}</strong></p>
    @endif

    <h1>Rx</h1>
    <table class="lines">
        <thead><tr><th style="width: 4%">#</th><th style="width: 34%">Medicine</th><th>How to take</th><th style="width: 10%" class="r">Qty</th></tr></thead>
        <tbody>
        @foreach ($prescription->items as $i => $item)
            <tr>
                <td>{{ $i + 1 }}</td>
                <td><strong>{{ $item->medicine }}</strong></td>
                <td>
                    {{ implode(' · ', array_filter([$item->dose, $item->frequency?->english(), $item->days ? $item->days.' '.str('day')->plural($item->days) : null, $item->timing?->english()])) }}
                    @if ($item->frequency || $item->timing)
                        <div class="ur">{{ implode(' · ', array_filter([$item->frequency?->urdu(), $item->days ? $item->days.' din' : null, $item->timing?->urdu()])) }}</div>
                    @endif
                    @if ($item->instructions)
                        <div>{{ $item->instructions }}</div>
                    @endif
                </td>
                <td class="r">{{ $item->quantity !== null ? rtrim(rtrim((string) $item->quantity, '0'), '.') : '' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    @if ($prescription->notes)
        <h2>Advice</h2>
        <div class="box">{{ $prescription->notes }}</div>
    @endif

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>Amended {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} by {{ $a->user?->name }}: {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <div class="sign">
        <span>{{ $doctor?->displayName() ?? 'Doctor' }}{{ $prescription->signed_at ? ' · signed '.$prescription->signed_at->timezone('Asia/Karachi')->format('d M Y') : ' · not signed' }}</span>
    </div>
    <div class="foot">{{ $prescription->number() }} · Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
