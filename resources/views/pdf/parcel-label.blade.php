<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Parcel labels</title>
    <style>
        * { box-sizing: border-box; }
        @page { margin: {{ $layout === 'sticker' ? '0' : '18px' }}; }
        body { font-family: 'DejaVu Sans', 'Helvetica', sans-serif; color: #111827; margin: 0; font-size: 10px; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .label { border: 1px solid #111827; padding: 10px; overflow: hidden; }
        .sticker { height: 416px; margin: 8px; page-break-after: always; }
        .sticker:last-child { page-break-after: auto; }
        .cell { width: 50%; padding: 5px; }
        .cell .label { height: 385px; }
        .shop-name { font-size: 12px; font-weight: bold; }
        .title { font-size: 7px; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; }
        .barcode { text-align: center; margin: 8px 0 6px; }
        .barcode img { width: 200px; height: 48px; }
        .number { font-size: 15px; font-weight: bold; letter-spacing: 1px; }
        .city { font-size: 18px; font-weight: bold; text-transform: uppercase; }
        .to { border-top: 1px solid #111827; padding-top: 6px; margin-top: 4px; }
        .name { font-size: 13px; font-weight: bold; }
        .cod { border: 2px solid #111827; text-align: center; padding: 5px; margin: 8px 0; font-size: 15px; font-weight: bold; }
        .foot { font-size: 9px; color: #374151; }
        .rtl { direction: rtl; }
    </style>
</head>
<body>
@php
    $one = function (array $label) use ($shop) {
        return view('pdf.partials.parcel-label', ['shop' => $shop, 'parcel' => $label['parcel'], 'barcode' => $label['barcode']])->render();
    };
@endphp
@if ($layout === 'sticker')
@foreach ($labels as $label)
<div class="label sticker">{!! $one($label) !!}</div>
@endforeach
@else
@foreach ($labels->chunk(4) as $page)
<table @if (! $loop->last) style="page-break-after: always;" @endif>
@foreach ($page->chunk(2) as $row)
<tr>
@foreach ($row as $label)
<td class="cell"><div class="label">{!! $one($label) !!}</div></td>
@endforeach
@if ($row->count() === 1)<td class="cell"></td>@endif
</tr>
@endforeach
</table>
@endforeach
@endif
</body>
</html>
