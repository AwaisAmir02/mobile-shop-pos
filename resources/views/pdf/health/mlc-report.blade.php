@php($tz = App\Support\DoseSchedule::TIMEZONE)
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Medico-legal report {{ $record->mlc_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>Medico-legal report</h1>
    <table class="patient">
        <tr>
            <td><span class="k">MLC no.</span> {{ $record->mlc_no }}</td>
            <td><span class="k">Kind of case</span> {{ $record->case_type->label() }}</td>
            <td class="r"><span class="k">Came in</span>
                {{ $record->arrival ? 'Emergency, '.$record->arrival->er_no : ($record->admission ? 'Admission '.$record->admission->admission_no : '—') }}</td>
        </tr>
        <tr>
            <td><span class="k">Examined</span> {{ $record->reported_at->timezone($tz)->format('d M Y g:i A') }}</td>
            <td><span class="k">Happened</span> {{ $record->incident_at?->timezone($tz)->format('d M Y g:i A') ?? '—' }}</td>
            <td class="r"><span class="k">Brought by</span> {{ $record->brought_by ?? '—' }}</td>
        </tr>
        @if ($patient->cnic)
            <tr><td colspan="3"><span class="k">CNIC</span> {{ $patient->cnic }}</td></tr>
        @endif
    </table>

    <h2>Police</h2>
    <table class="patient">
        <tr>
            <td><span class="k">Police station</span> {{ $record->police_station ?? '—' }}</td>
            <td><span class="k">Informed</span> {{ $record->police_informed_at?->timezone($tz)->format('d M Y g:i A') ?? '—' }}</td>
            <td class="r"><span class="k">Docket / rapat no.</span> {{ $record->docket_no ?? '—' }}</td>
        </tr>
        <tr>
            <td colspan="3"><span class="k">Officer</span>
                {{ collect([$record->officer_rank, $record->officer_name])->filter()->join(' ') ?: '—' }}{{ $record->officer_number ? ', no. '.$record->officer_number : '' }}</td>
        </tr>
    </table>

    <h2>Findings (injuries, examination)</h2>
    <div class="box">{{ $record->findings ?? '—' }}</div>

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>{{ $a->field }} corrected {{ $a->created_at->timezone($tz)->format('d M Y') }} by {{ $a->user?->name }}: {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <p class="muted">Copy for the police. The hospital keeps the original in its medico-legal register.</p>
    <div class="sign"><span>{{ $doctor?->displayName() ?? 'Medical officer' }}</span></div>
    <div class="foot">Printed {{ now($tz)->format('d M Y g:i A') }}</div>
</body>
</html>
