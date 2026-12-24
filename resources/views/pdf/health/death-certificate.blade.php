<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Death certificate {{ $record->record_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>Death certificate</h1>
    <table class="patient">
        <tr>
            <td><span class="k">Register no.</span> {{ $record->record_no }}</td>
            <td><span class="k">Died</span> {{ $record->died_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</td>
            <td class="r"><span class="k">Where</span>
                {{ $record->admission ? 'Admission '.$record->admission->admission_no : ($record->arrival ? 'Emergency, '.$record->arrival->er_no : '—') }}</td>
        </tr>
        @if ($patient->cnic)
            <tr><td colspan="3"><span class="k">CNIC</span> {{ $patient->cnic }}</td></tr>
        @endif
    </table>

    <h2>Cause of death</h2>
    <div class="box">{{ $record->cause ?? '—' }}{{ $record->icd_code ? ($record->cause ? "\n" : '').$record->icd_code.' '.$record->icd_label : '' }}</div>

    <table class="patient">
        <tr><td><span class="k">Next of kin</span> {{ $record->next_of_kin ?? '—' }}{{ $record->kin_relation ? ' ('.$record->kin_relation.')' : '' }}</td>
            <td class="r"><span class="k">Kin's CNIC</span> {{ $record->kin_cnic ?? '—' }}</td></tr>
        <tr><td><span class="k">Body handed to</span> {{ $record->body_handed_to ?? '—' }}</td>
            <td class="r"><span class="k">At</span> {{ $record->body_handed_at?->timezone('Asia/Karachi')->format('d M Y g:i A') ?? '—' }}</td></tr>
    </table>

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>{{ $a->field }} corrected {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y') }} by {{ $a->user?->name }}: {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <p class="muted">For registration of the death at the union council or NADRA, and the cancellation of the CNIC.</p>
    <div class="sign"><span>{{ $doctor?->displayName() ?? 'Certifying doctor' }}</span></div>
    <div class="foot">Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
