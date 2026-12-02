<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 32px; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 12px; }
        h1 { font-size: 20px; margin: 0; }
        .muted { color: #475569; }
        .powered-by { margin-top: 18px; text-align: center; font-size: 9px; color: #cbd5e1; }
        .option { border: 1px solid #cbd5e1; border-radius: 6px; padding: 10px 12px; margin-top: 12px; }
        .option h2 { font-size: 15px; margin: 0 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 2px 0; vertical-align: top; }
        .right { text-align: right; }
        .total { font-weight: bold; border-top: 1px solid #cbd5e1; padding-top: 4px; }
        .terms { margin-top: 16px; font-size: 11px; color: #334155; line-height: 1.6; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td>@if ($shop->branding_enabled && $shop->logoDataUri())<img src="{{ $shop->logoDataUri() }}" style="max-height: 40px; max-width: 160px; margin-bottom: 4px;">@endif<h1>{{ $shop->invoiceDisplayName() }}</h1><div class="muted">{{ $shop->invoiceAddress() ?? $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div></td>
            <td class="right"><strong>Catering quote {{ $event->reference() }}</strong><br><span class="muted">{{ now(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M Y') }}</span></td>
        </tr>
    </table>

    <p style="margin-top: 14px;">
        <strong>For:</strong> {{ $event->customer->name }}{{ $event->customer->phone ? ' · '.$event->customer->phone : '' }}<br>
        <strong>Event:</strong> {{ $event->title }} · {{ $event->event_date->format('l d M Y') }}{{ $event->event_time ? ' at '.\Carbon\Carbon::parse($event->event_time)->format('g:i a') : '' }}<br>
        @if ($event->venue)<strong>Venue:</strong> {{ $event->venue }}<br>@endif
        <strong>Guests expected:</strong> {{ $event->guests_expected }}
    </p>

    @foreach ($event->options as $option)
        <div class="option">
            <h2>{{ $option->name }} · Rs {{ number_format((float) $option->per_head_price, 0) }} per head</h2>
            <table>
                @foreach ($option->items as $item)
                    @if ($item->kind === \App\Enums\CateringItemKind::Dish)
                        <tr><td>{{ $item->name }}</td><td class="right muted">{{ (float) $item->portions_per_head != 1.0 ? \App\Support\Quantity::plain($item->portions_per_head).' per head' : '' }}</td></tr>
                    @else
                        <tr><td>{{ $item->name }}</td><td class="right">Rs {{ number_format((float) $item->amount, 0) }}</td></tr>
                    @endif
                @endforeach
                <tr><td class="total">For {{ $event->guests_expected }} guests</td><td class="right total">Rs {{ number_format($option->totalFor($event->guests_expected), 0) }}</td></tr>
            </table>
        </div>
    @endforeach

    <div class="terms">
        Prices are before any sales tax, which is added on the bill at our rates.<br>
        The bill is for the final number of guests served, and never for fewer than the number you guarantee when you confirm.<br>
        A deposit confirms the booking. If the event is cancelled within {{ $forfeitDays }} {{ $forfeitDays === 1 ? 'day' : 'days' }} of its date, the deposit is kept.
    </div>
    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</body>
</html>
