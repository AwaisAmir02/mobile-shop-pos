<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Discharge summary {{ $admission->admission_no }}</title>
    @include('pdf.health.style')
</head>
<body>
    @include('pdf.health.head')

    <h1>Discharge summary</h1>
    <table class="patient">
        <tr>
            <td><span class="k">Admission</span> {{ $admission->admission_no }}</td>
            <td><span class="k">Admitted</span> {{ $admission->admitted_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</td>
            <td><span class="k">Discharged</span> {{ $admission->discharged_at?->timezone('Asia/Karachi')->format('d M Y g:i A') ?? '—' }}</td>
            <td class="r"><span class="k">Outcome</span> {{ $admission->discharge_type?->label() ?? '—' }}</td>
        </tr>
    </table>

    @if ($admission->icd_code || $admission->reason)
        <h2>Reason for admission</h2>
        <div class="box">{{ $admission->reason }}{{ $admission->icd_code ? ($admission->reason ? "\n" : '').$admission->icd_code.' '.$admission->icd_label : '' }}</div>
    @endif

    @foreach (['final_diagnosis' => 'Final diagnosis', 'course' => 'Course in hospital', 'procedures_done' => 'Procedures done', 'discharge_medication' => 'Medicines on discharge', 'discharge_advice' => 'Advice'] as $field => $label)
        @if ($admission->{$field})
            <h2>{{ $label }}</h2>
            <div class="box">{{ $admission->{$field} }}</div>
        @endif
    @endforeach

    @if ($admission->follow_up_on)
        <p><span class="k">Follow-up</span> <strong>{{ $admission->follow_up_on->format('d M Y') }}</strong></p>
    @endif

    @if ($amendments->isNotEmpty())
        <div class="amended">
            @foreach ($amendments as $a)
                <div>{{ str_replace('_', ' ', ucfirst($a->field)) }} amended {{ $a->created_at->timezone('Asia/Karachi')->format('d M Y g:i A') }} by {{ $a->user?->name }}: {{ $a->reason }}</div>
            @endforeach
        </div>
    @endif

    <div class="sign"><span>{{ $doctor?->displayName() ?? 'Attending doctor' }}{{ $admission->summary_signed_at ? ' · signed '.$admission->summary_signed_at->timezone('Asia/Karachi')->format('d M Y') : ' · not signed' }}</span></div>
    <div class="foot">Printed {{ now('Asia/Karachi')->format('d M Y g:i A') }}</div>
</body>
</html>
