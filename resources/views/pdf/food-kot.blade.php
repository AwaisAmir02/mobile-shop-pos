{{-- A kitchen order ticket (Food group P1), printed from the browser on an 80mm or 58mm printer: one block per station. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket {{ $kot }} · {{ $order->label() }}</title>
    <style>
        @page { size: 80mm auto; margin: 3mm; }
        body { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 14px; color: #000; margin: 0; width: 74mm; }
        .station { page-break-after: always; padding-bottom: 6px; }
        .station:last-child { page-break-after: auto; }
        h1 { font-size: 20px; margin: 0; }
        h2 { font-size: 16px; margin: 6px 0 2px; border-top: 2px dashed #000; padding-top: 4px; }
        .meta { font-size: 12px; margin: 2px 0 6px; }
        .line { margin: 4px 0; font-size: 16px; font-weight: bold; }
        .mods { font-size: 13px; font-weight: normal; margin-left: 14px; }
        .note { font-size: 13px; font-weight: bold; margin-left: 14px; }
        .no-print { margin: 8px 0; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body onload="window.print()">
    <div class="no-print"><button onclick="window.print()">Print</button></div>
    @foreach ($stations as $stationName => $lines)
        <div class="station" data-kot-station="{{ $stationName }}">
            <h1>{{ $order->label() }}</h1>
            <p class="meta">Ticket {{ $kot }} · {{ $order->order_type->label() }} · {{ $lines->first()->sent_at?->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M g:i a') }}{{ $order->waiter ? ' · '.$order->waiter->name : '' }}</p>
            <h2>{{ $stationName }}</h2>
            @foreach ($lines as $line)
                <div class="line">{{ \App\Support\Quantity::plain($line->quantity) }} × {{ $line->name }}
                    @if ($line->modifiers)
                        <div class="mods">{{ $line->modifierText() }}</div>
                    @endif
                    @if ($line->note)
                        <div class="note">** {{ $line->note }} **</div>
                    @endif
                    @if ($line->status === \App\Enums\FoodItemStatus::Void)
                        <div class="note">VOID: {{ $line->void_reason }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach
</body>
</html>
