<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Report cards</title>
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
        .copy-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #0033a9; text-align: right; }
        .meta { font-size: 9.5px; color: #475569; }
        .meta b { color: #1e293b; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.lines th { text-align: left; font-size: 8.5px; text-transform: uppercase; color: #64748b; border-bottom: 1px solid #cbd5e1; padding: 3px 0; }
        table.lines td { padding: 3px 0; border-bottom: 1px solid #eef2f7; }
        table.lines .num { text-align: right; white-space: nowrap; }
        .fail { color: #b91c1c; font-weight: bold; }
        table.summary { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.summary td { padding: 4px 6px; border: 1px solid #cbd5e1; text-align: center; }
        table.summary .label { font-size: 8px; text-transform: uppercase; color: #64748b; display: block; }
        table.summary .value { font-size: 13px; font-weight: bold; color: #022157; }
        .sign { margin-top: 22px; font-size: 9px; color: #475569; }
        .sign td { width: 33%; padding-top: 18px; border-top: 1px solid #94a3b8; text-align: center; }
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
            <td class="copy-label">Report card · {{ $copy }}</td>
        </tr></table>
    </div>
    <div class="meta"><b>{{ $exam->name }}</b>{{ $exam->held_on ? ' · '.$exam->held_on->format('M Y') : '' }}</div>
    <div class="meta">Student: <b>{{ $p['student']->name }}</b> · {{ $p['student']->admission_no }}{{ $p['group'] !== '' ? ' · '.$p['group'] : '' }}{{ $p['student']->roll_no ? ' · Roll no. '.$p['student']->roll_no : '' }}</div>

    <table class="lines">
        <thead><tr><th>Subject</th><th class="num">Total</th><th class="num">Pass</th><th class="num">Obtained</th><th class="num">Grade</th></tr></thead>
        <tbody>
        @foreach ($p['papers'] as $row)
            <tr>
                <td>{{ $row['subject'] }}{{ $row['batch'] ? ' ('.$row['paper']->batch?->name.')' : '' }}</td>
                <td class="num">{{ \App\Actions\Exams::number($row['max']) }}</td>
                <td class="num">{{ \App\Actions\Exams::number($row['pass']) }}</td>
                <td class="num {{ $row['entered'] && ! $row['passed'] ? 'fail' : '' }}">{{ ! $row['entered'] ? '—' : ($row['absent'] ? 'Absent' : \App\Actions\Exams::number($row['obtained'])) }}</td>
                <td class="num">{{ $row['grade'] }}{{ $row['position'] ? ' · '.$row['position'].' in batch' : '' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="summary"><tr>
        <td><span class="label">Marks</span><span class="value">{{ \App\Actions\Exams::number($p['obtained']) }} / {{ \App\Actions\Exams::number($p['total']) }}</span></td>
        <td><span class="label">Percentage</span><span class="value">{{ \App\Actions\Exams::number($p['percent']) }}%</span></td>
        <td><span class="label">Grade</span><span class="value">{{ $p['grade'] !== '' ? $p['grade'] : '—' }}</span></td>
        <td><span class="label">Result</span><span class="value {{ $p['complete'] && ! $p['passed'] ? 'fail' : '' }}">{{ ! $p['complete'] ? 'Incomplete' : ($p['passed'] ? 'Pass' : 'Fail') }}</span></td>
        <td><span class="label">Position</span><span class="value">{{ $p['position'] ? $p['positionLabel'] : '—' }}</span></td>
    </tr></table>
    @if ($p['remark'] !== '')
    <div class="meta" style="margin-top: 6px;">Remarks: {{ $p['remark'] }}</div>
    @endif

    <table class="sign"><tr><td>Class teacher</td><td>Principal</td><td>Parent / guardian</td></tr></table>
</div>
@endforeach
<div class="powered-by">{{ config('branding.powered_by') }}</div>
</div>
@endforeach
</body>
</html>
