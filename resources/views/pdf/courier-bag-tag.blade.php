<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $bag->number }}</title>
    <style>
        @page { margin: 0; }
        body { font-family: 'DejaVu Sans', 'Helvetica', sans-serif; color: #111827; margin: 0; font-size: 11px; }
        .tag { border: 2px solid #111827; margin: 8px; padding: 12px; height: 388px; text-align: center; }
        .shop-name { font-size: 13px; font-weight: bold; }
        .title { font-size: 8px; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; margin-top: 16px; }
        .to { font-size: 28px; font-weight: bold; text-transform: uppercase; }
        .barcode img { width: 230px; height: 60px; margin-top: 18px; }
        .number { font-size: 18px; font-weight: bold; letter-spacing: 1px; margin-top: 4px; }
        .count { font-size: 15px; font-weight: bold; margin-top: 18px; }
    </style>
</head>
<body>
    <div class="tag">
        <div class="shop-name">{{ $shop->invoiceDisplayName() }}</div>
        <div class="title">Bag to</div>
        <div class="to">{{ $bag->toBranch?->name }}</div>
        <div>From {{ $bag->fromBranch?->name }}</div>
        <div class="barcode"><img src="{{ $barcode }}" alt=""></div>
        <div class="number">{{ $bag->number }}</div>
        <div class="count">{{ $count }} {{ $count === 1 ? 'parcel' : 'parcels' }}</div>
        @if ($bag->seal_number)<div>Seal {{ $bag->seal_number }}</div>@endif
        <div>{{ $bag->sealed_at?->timezone('Asia/Karachi')->format('d M Y, g:i a') }}</div>
    </div>
</body>
</html>
