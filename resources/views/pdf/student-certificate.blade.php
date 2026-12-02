<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $certificate->kind->label() }} {{ $certificate->number }}</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 40px 48px; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #1e293b; font-size: 12px; margin: 0; }
        .frame { border: 3px double #0033a9; padding: 28px 34px; min-height: 900px; }
        .head { text-align: center; border-bottom: 2px solid #0033a9; padding-bottom: 10px; }
        .meta { font-size: 10px; color: #475569; }
        h1 { text-align: center; font-size: 22px; letter-spacing: 2px; text-transform: uppercase; color: #022157; margin: 22px 0 4px; }
        .number { text-align: center; font-size: 10px; color: #64748b; }
        table.facts { width: 100%; border-collapse: collapse; margin-top: 22px; }
        table.facts td { padding: 7px 0; border-bottom: 1px dotted #94a3b8; }
        table.facts td.k { width: 38%; color: #475569; }
        table.facts td.v { font-weight: bold; }
        .body { margin-top: 22px; line-height: 1.7; }
        .sign { margin-top: 70px; width: 100%; border-collapse: collapse; }
        .sign td { width: 50%; padding-top: 6px; border-top: 1px solid #94a3b8; text-align: center; font-size: 10px; color: #475569; }
        .sign td.gap { border-top: 0; }
        .powered-by { margin-top: 30px; text-align: center; font-size: 9px; color: #cbd5e1; }
    </style>
</head>
<body>
<div class="frame">
    <div class="head">
        @include('pdf.partials.branded-shop-name', ['shop' => $shop])
        <div class="meta">{{ $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div>
    </div>

    <h1>{{ $certificate->kind === \App\Enums\CertificateKind::Leaving ? 'School leaving certificate' : 'Character certificate' }}</h1>
    <div class="number">No. {{ $certificate->number }} · Issued {{ $certificate->issued_on->format('d M Y') }}</div>

    <table class="facts">
        <tr><td class="k">Name</td><td class="v">{{ $d['name'] ?? '' }}</td></tr>
@if (! empty($d['guardian']))
        <tr><td class="k">{{ ($d['relation'] ?? null) === 'Mother' ? 'Mother\'s name' : (($d['relation'] ?? null) === 'Father' ? 'Father\'s name' : 'Parent / guardian') }}</td><td class="v">{{ $d['guardian'] }}</td></tr>
@endif
        <tr><td class="k">Admission no.</td><td class="v">{{ $d['admission_no'] ?? '' }}</td></tr>
@if (! empty($d['date_of_birth']))
        <tr><td class="k">Date of birth</td><td class="v">{{ \Carbon\Carbon::parse($d['date_of_birth'])->format('d M Y') }}</td></tr>
@endif
        <tr><td class="k">Admitted on</td><td class="v">{{ ! empty($d['admitted_on']) ? \Carbon\Carbon::parse($d['admitted_on'])->format('d M Y') : '' }}</td></tr>
        <tr><td class="k">{{ $certificate->kind === \App\Enums\CertificateKind::Leaving ? 'Class when leaving' : 'Class' }}</td><td class="v">{{ $d['class'] ?? '' }}</td></tr>
@if ($certificate->kind === \App\Enums\CertificateKind::Leaving)
        <tr><td class="k">Left on</td><td class="v">{{ ! empty($d['left_on']) ? \Carbon\Carbon::parse($d['left_on'])->format('d M Y') : '' }}</td></tr>
@if (! empty($d['left_reason']))
        <tr><td class="k">Reason for leaving</td><td class="v">{{ $d['left_reason'] }}</td></tr>
@endif
@endif
    </table>

    <div class="body">
@if ($certificate->kind === \App\Enums\CertificateKind::Leaving)
        This is to certify that {{ $d['name'] ?? '' }} studied at {{ $shop->invoiceDisplayName() }}{{ ! empty($d['admitted_on']) ? ' from '.\Carbon\Carbon::parse($d['admitted_on'])->format('d M Y') : '' }}{{ ! empty($d['left_on']) ? ' to '.\Carbon\Carbon::parse($d['left_on'])->format('d M Y') : '' }}.
@else
        This is to certify that {{ $d['name'] ?? '' }} is a student of {{ $shop->invoiceDisplayName() }}.
@endif
@if ($certificate->conduct)
        <br>{{ $certificate->conduct }}
@endif
    </div>

    <table class="sign"><tr><td>Class teacher</td><td class="gap" style="width: 12%;"></td><td>Principal</td></tr></table>
    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</div>
</body>
</html>
