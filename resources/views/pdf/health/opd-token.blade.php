<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $label }}</title>
    <style>
        @page { margin: 10px; }
        body { font-family: 'Helvetica', 'Arial', sans-serif; color: #0f172a; text-align: center; margin: 0; font-size: 11px; }
        .shop-name { font-size: 14px; font-weight: bold; }
        .token { font-size: 40px; font-weight: bold; margin: 10px 0 4px; }
        .muted { color: #475569; font-size: 10px; }
        .line { border-top: 1px dashed #94a3b8; margin: 8px 0; }
    </style>
</head>
<body>
    <div class="shop-name">{{ $shop->invoiceDisplayName() }}</div>
    <div class="line"></div>
    <div class="token">{{ $label }}</div>
    <div><strong>{{ $doctor?->displayName() }}</strong></div>
    <div class="muted">{{ $appointment->appointment_date->format('D d M Y') }}</div>
    <div class="line"></div>
    <div>{{ $patient?->name }}</div>
    <div class="muted">{{ $patient?->mr_no }}</div>
    <div class="line"></div>
    <div class="muted">Please wait to be called.</div>
</body>
</html>
