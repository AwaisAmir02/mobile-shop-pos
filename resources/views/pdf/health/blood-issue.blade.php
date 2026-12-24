@php($tz = App\Support\DoseSchedule::TIMEZONE)
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Blood issue {{ $unit->unit_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>Blood issue and transfusion record</h1>
    <table class="patient">
        <tr>
            <td><span class="k">Request</span> {{ $request->request_no }}</td>
            <td><span class="k">Patient's group</span> {{ $request->patient_group?->label() ?? 'Not grouped' }}</td>
            <td class="r"><span class="k">Where</span> {{ $request->admission ? 'Admission '.$request->admission->admission_no : 'Emergency / OPD' }}</td>
        </tr>
        <tr>
            <td><span class="k">Unit</span> {{ $unit->unit_no }}</td>
            <td><span class="k">Component</span> {{ $unit->component->label() }}, {{ $unit->blood_group?->label() }}</td>
            <td class="r"><span class="k">Expires</span> {{ $unit->expires_at->timezone($tz)->format('d M Y') }}</td>
        </tr>
        <tr>
            <td colspan="2"><span class="k">Cross-match</span>
                @if ($issue->releasedBy)
                    Not done: released in an emergency by Dr {{ $issue->releasedBy->name }}
                @elseif ($match)
                    {{ $match->result->label() }}, {{ $match->done_at->timezone($tz)->format('d M g:i A') }}{{ $match->method ? ' ('.$match->method.')' : '' }}
                @else
                    Not needed for this component
                @endif
            </td>
            <td class="r"><span class="k">Requested by</span> {{ $doctor?->displayName() ?? '—' }}</td>
        </tr>
        <tr>
            <td><span class="k">Issued</span> {{ $issue->issued_at->timezone($tz)->format('d M Y g:i A') }}</td>
            <td><span class="k">By</span> {{ $issue->user?->name }}</td>
            <td class="r"><span class="k">Received by</span> {{ $issue->received_by }}</td>
        </tr>
    </table>

    <h2>At the bedside</h2>
    <table class="patient">
        <tr><td>Patient's name and MR no. checked against the bag: ________</td><td class="r">Second checker: ________</td></tr>
        <tr><td>Started: {{ $issue->transfusion_started_at?->timezone($tz)->format('d M g:i A') ?? '________' }}</td>
            <td class="r">Finished: {{ $issue->transfusion_ended_at?->timezone($tz)->format('d M g:i A') ?? '________' }}</td></tr>
        <tr><td colspan="2">Any reaction? Stop the transfusion, keep the bag, tell the doctor and the blood bank.</td></tr>
    </table>

    <div class="sign"><span>Blood bank</span></div>
    <div class="foot">Printed {{ now($tz)->format('d M Y g:i A') }}</div>
</body>
</html>
