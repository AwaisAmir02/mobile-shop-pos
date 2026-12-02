<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Student ID cards</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: 0; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #1e293b; margin: 0; font-size: 8.5px; }
        .card { padding: 8px 10px; height: 153px; page-break-after: always; overflow: hidden; }
        .card:last-child { page-break-after: auto; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .title { font-size: 7px; text-transform: uppercase; letter-spacing: 2px; color: #64748b; }
        .name { font-size: 12px; font-weight: bold; color: #022157; margin-top: 3px; }
        .line { margin-top: 1px; color: #334155; }
        .photo { width: 52px; height: 62px; border: 1px solid #cbd5e1; }
        .qr { width: 62px; height: 62px; }
        .foot { font-size: 7px; color: #64748b; margin-top: 3px; }
        .powered-by { font-size: 6px; color: #94a3b8; margin-top: 1px; }
    </style>
</head>
<body>
@foreach ($cards as $c)
<div class="card">
    <table><tr>
        <td colspan="3">@include('pdf.partials.branded-shop-name', ['shop' => $shop])<div class="title">Student card</div></td>
    </tr><tr>
        <td style="width: 58px; padding-top: 4px;">
@if ($c['photo'])
            <img class="photo" src="{{ $c['photo'] }}" alt="">
@else
            <div class="photo"></div>
@endif
        </td>
        <td style="padding-top: 2px;">
            <div class="name">{{ $c['name'] }}</div>
            <div class="line">{{ $c['class'] }}</div>
            <div class="line">Adm. no. {{ $c['admission_no'] }}</div>
@if ($c['parent_phone'])
            <div class="line">Parent: {{ $c['parent_phone'] }}</div>
@endif
@if ($c['address'])
            <div class="line">{{ \Illuminate\Support\Str::limit($c['address'], 70) }}</div>
@endif
        </td>
        <td style="width: 64px; text-align: right; padding-top: 4px;"><img class="qr" src="{{ $c['qr'] }}" alt=""></td>
    </tr></table>
    <div class="foot">If found, please call the school{{ $shop->phone ? ' on '.$shop->phone : '' }}.</div>
    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</div>
@endforeach
</body>
</html>
