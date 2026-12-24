<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Birth slip {{ $record->record_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head', ['patient' => $patient])

    <h1>Birth notification</h1>
    <table class="patient">
        <tr>
            <td><span class="k">Register no.</span> {{ $record->record_no }}</td>
            <td><span class="k">Born</span> {{ $record->born_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</td>
            <td class="r"><span class="k">Admission</span> {{ $record->admission?->admission_no }}</td>
        </tr>
    </table>

    <table class="patient">
        <tr><td><span class="k">Baby</span> {{ $record->gender?->label() ?? 'Sex not recorded' }}{{ $record->weight_grams ? ', '.number_format($record->weight_grams).' g' : '' }}</td>
            <td><span class="k">Outcome</span> {{ $record->outcome->label() }}</td>
            <td class="r"><span class="k">Delivery</span> {{ $record->delivery->label() }}</td></tr>
        <tr><td><span class="k">Mother</span> {{ $patient->name }}{{ $patient->cnic ? ' · CNIC '.$patient->cnic : '' }}</td>
            <td colspan="2"><span class="k">Father</span> {{ $record->father_name ?? '—' }}</td></tr>
    </table>

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>{{ $a->field }} corrected {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y') }} by {{ $a->user?->name }}: {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <p class="muted">For registration of the birth at the union council or NADRA. Take this slip with the parents' CNICs.</p>
    <div class="sign"><span>{{ $doctor?->displayName() ?? 'Attending doctor' }}</span></div>
    <div class="foot">Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
