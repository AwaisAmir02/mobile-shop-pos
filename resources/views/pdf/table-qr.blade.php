<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 28px; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; text-align: center; }
        .shop { font-size: 24px; font-weight: bold; margin-top: 10px; }
        .table { font-size: 40px; font-weight: bold; margin-top: 14px; }
        .headline { font-size: 20px; font-weight: bold; color: #0f766e; margin-top: 12px; }
        .sub { font-size: 13px; color: #475569; margin-top: 6px; }
        .qr { margin-top: 18px; }
        .qr img { width: 290px; height: 290px; }
        .steps { font-size: 12px; color: #334155; margin-top: 14px; line-height: 1.7; }
        .footer { position: fixed; bottom: 0; left: 0; right: 0; font-size: 9px; color: #94a3b8; }
    </style>
</head>
<body>
    @if ($shop->branding_enabled && $shop->logoDataUri())
        <img src="{{ $shop->logoDataUri() }}" style="max-height: 60px; max-width: 200px;">
    @endif
    <div class="shop">{{ $shop->invoiceDisplayName() }}</div>
    <div class="table">Table {{ $table->name }}</div>
    <div class="headline">Scan to see the menu and order</div>
    <div class="sub">Menu dekhne aur order karne ke liye scan karein</div>
    <div class="qr"><img src="{{ $qrImage }}"></div>
    <div class="steps">
        1. Open your phone camera &nbsp;·&nbsp; 2. Point at the code &nbsp;·&nbsp; 3. Choose and send<br>
        You pay at the end, as usual.
    </div>
    <div class="footer">{{ config('branding.powered_by') }}</div>
</body>
</html>
