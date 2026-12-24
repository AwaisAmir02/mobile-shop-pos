@php
    use App\Actions\Exams;
    use App\Actions\SemesterFees;
    use App\Support\GradePoints;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Transcript {{ $student->admission_no }}</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 30px 36px; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #1e293b; font-size: 10px; margin: 0; }
        .head { text-align: center; border-bottom: 2px solid #0033a9; padding-bottom: 8px; }
        .meta { font-size: 9.5px; color: #475569; }
        h1 { text-align: center; font-size: 17px; letter-spacing: 2px; text-transform: uppercase; color: #022157; margin: 14px 0 8px; }
        table.facts { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        table.facts td { padding: 3px 0; font-size: 10px; }
        table.facts td.k { width: 18%; color: #475569; }
        table.facts td.v { width: 32%; font-weight: bold; }
        .semester { margin-top: 10px; page-break-inside: avoid; }
        .semester h2 { font-size: 11px; color: #022157; margin: 0 0 3px; border-bottom: 1px solid #cbd5e1; padding-bottom: 2px; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th { text-align: left; font-size: 8px; text-transform: uppercase; color: #64748b; border-bottom: 1px solid #cbd5e1; padding: 2px 0; }
        table.lines td { padding: 2px 0; border-bottom: 1px solid #eef2f7; }
        table.lines .num { text-align: right; white-space: nowrap; }
        .muted { color: #94a3b8; }
        .totals { text-align: right; font-size: 9.5px; margin-top: 3px; }
        .totals b { color: #022157; }
        table.summary { width: 100%; border-collapse: collapse; margin-top: 14px; }
        table.summary td { padding: 5px 6px; border: 1px solid #cbd5e1; text-align: center; }
        table.summary .label { font-size: 8px; text-transform: uppercase; color: #64748b; display: block; }
        table.summary .value { font-size: 14px; font-weight: bold; color: #022157; }
        .key { margin-top: 8px; font-size: 8.5px; color: #64748b; }
        .sign { margin-top: 40px; width: 100%; border-collapse: collapse; }
        .sign td { width: 40%; padding-top: 5px; border-top: 1px solid #94a3b8; text-align: center; font-size: 9px; color: #475569; }
        .sign td.gap { border-top: 0; width: 20%; }
        .powered-by { margin-top: 18px; text-align: center; font-size: 8px; color: #cbd5e1; }
    </style>
</head>
<body>
    <div class="head">
        @include('pdf.partials.branded-shop-name', ['shop' => $shop])
        <div class="meta">{{ $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div>
    </div>

    <h1>Transcript</h1>

    <table class="facts">
        <tr>
            <td class="k">Name</td><td class="v">{{ $student->name }}</td>
            <td class="k">Registration no.</td><td class="v">{{ $student->admission_no }}</td>
        </tr>
        <tr>
            <td class="k">Programme</td><td class="v">{{ $student->section?->schoolClass?->name }}</td>
            <td class="k">Admitted on</td><td class="v">{{ $student->admitted_on?->format('d M Y') }}</td>
        </tr>
    </table>

@forelse ($record['semesters'] as $entry)
    <div class="semester">
        <h2>{{ $entry['semester']->name }} <span class="meta">· {{ $entry['semester']->datesLabel() }}</span></h2>
        <table class="lines">
            <thead><tr><th style="width: 14%;">Code</th><th>Course</th><th class="num">Credit hrs</th><th class="num">Marks</th><th class="num">Grade</th><th class="num">Points</th></tr></thead>
            <tbody>
            @foreach ($entry['courses'] as $course)
                @php($row = $course['row'])
                <tr class="{{ $course['superseded'] ? 'muted' : '' }}">
                    <td>{{ $row->subject?->code }}</td>
                    <td>{{ $row->subject?->name }}{{ $row->is_repeat ? ' (repeat)' : '' }}{{ $course['superseded'] ? ' (not counted: repeated)' : '' }}</td>
                    <td class="num">{{ Exams::number((float) $row->credit_hours) }}</td>
                    <td class="num">{{ $row->marks !== null && ! $row->isWithdrawn() ? Exams::number((float) $row->marks) : '—' }}</td>
                    <td class="num">{{ $row->gradeLabel() }}</td>
                    <td class="num">{{ $row->counts() ? number_format((float) $row->grade_points, 2) : '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <div class="totals">
            Credit hours {{ SemesterFees::hoursLabel($entry['registered']) }} · GPA <b>{{ GradePoints::format($entry['gpa']) }}</b> · CGPA <b>{{ GradePoints::format($entry['cgpa']) }}</b>
        </div>
    </div>
@empty
    <p class="meta">No published semester results yet.</p>
@endforelse

    <table class="summary"><tr>
        <td><span class="label">Credit hours attempted</span><span class="value">{{ Exams::number($record['attempted']) }}</span></td>
        <td><span class="label">Credit hours earned</span><span class="value">{{ Exams::number($record['earned']) }}</span></td>
        <td><span class="label">CGPA (out of 4.00)</span><span class="value">{{ GradePoints::format($record['cgpa']) }}</span></td>
    </tr></table>

    <div class="key">W: withdrawn · I: incomplete · A repeated course counts once in CGPA, at its better grade; the other attempt is shown but not counted.</div>

    <table class="sign"><tr><td>Controller of examinations</td><td class="gap"></td><td>Principal</td></tr></table>
    <div class="meta" style="margin-top: 8px; text-align: center;">Printed {{ $printedOn->format('d M Y') }}</div>
    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</body>
</html>
