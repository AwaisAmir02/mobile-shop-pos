<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 32px; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 12px; }
        h1 { font-size: 20px; margin: 0; }
        h2 { font-size: 14px; margin: 16px 0 6px; border-bottom: 1px solid #cbd5e1; padding-bottom: 3px; }
        .muted { color: #475569; }
        .powered-by { margin-top: 18px; text-align: center; font-size: 9px; color: #cbd5e1; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 3px 4px; vertical-align: top; text-align: left; }
        th { font-size: 11px; color: #475569; border-bottom: 1px solid #e2e8f0; }
        .right { text-align: right; }
        .facts td { padding: 2px 0; }
        .box { display: inline-block; width: 10px; height: 10px; border: 1px solid #475569; }
    </style>
</head>
<body>
    <table>
        <tr>
            <td>
                @if ($shop->branding_enabled && $shop->logoDataUri())<img src="{{ $shop->logoDataUri() }}" style="max-height: 40px; max-width: 160px; margin-bottom: 4px;">@endif
                <h1>{{ $shop->invoiceDisplayName() }}</h1>
                <div class="muted">{{ $shop->invoiceAddress() ?? $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div>
            </td>
            <td class="right">
                <strong>Event sheet {{ $event->reference() }}</strong><br>
                <span class="muted">Printed {{ now(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M Y, g:i a') }}</span>
            </td>
        </tr>
    </table>

    <table class="facts" style="margin-top: 14px;">
        <tr><td style="width: 22%;"><strong>Event</strong></td><td>{{ $event->title }} · {{ $event->status->label() }}</td></tr>
        <tr>
            <td><strong>When</strong></td>
            <td>{{ $event->event_date->format('l d M Y') }}{{ $event->event_time ? ' at '.\Carbon\Carbon::parse($event->event_time)->format('g:i a') : '' }}</td>
        </tr>
        @if ($event->venue)<tr><td><strong>Venue</strong></td><td>{{ $event->venue }}</td></tr>@endif
        <tr><td><strong>Customer</strong></td><td>{{ $event->customer?->name }}{{ $event->customer?->phone ? ' · '.$event->customer->phone : '' }}</td></tr>
        <tr>
            <td><strong>Guests</strong></td>
            <td>
                {{ $event->guests_expected }} expected
                @if ($event->guests_guaranteed) · {{ $event->guests_guaranteed }} guaranteed @endif
                @if ($event->guests_final) · {{ $event->guests_final }} final @endif
            </td>
        </tr>
        @if ($event->note)<tr><td><strong>Note</strong></td><td>{{ $event->note }}</td></tr>@endif
    </table>

    <h2>{{ $event->chosenOption ? 'Menu: '.$event->chosenOption->name : 'Menu options (none chosen yet)' }}</h2>
    @forelse ($options as $option)
        @unless ($event->chosenOption)<p style="margin: 6px 0 2px;"><strong>{{ $option->name }}</strong></p>@endunless
        <table>
            @foreach ($option->items as $item)
                <tr>
                    <td>{{ $item->name }}</td>
                    <td class="right muted">
                        @if ($item->kind === \App\Enums\CateringItemKind::Dish && (float) $item->portions_per_head != 1.0)
                            {{ \App\Support\Quantity::plain($item->portions_per_head) }} per head
                        @elseif ($item->kind === \App\Enums\CateringItemKind::Extra)
                            extra
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
    @empty
        <p class="muted">No menu yet.</p>
    @endforelse

    @if ($prep !== [])
        <h2>Prep list, for {{ $event->billedGuests() }} guests</h2>
        <table>
            @foreach ($prep as $row)
                <tr><td>{{ $row['product']->name }}</td><td class="right">{{ $row['product']->unit->groupedAmount($row['quantity']) ?: \App\Support\Quantity::plain($row['quantity']) }}</td></tr>
            @endforeach
        </table>
    @endif

    <h2>Staff</h2>
    @if ($event->staff->isEmpty())
        <p class="muted">No one assigned yet.</p>
    @else
        <table>
            <tr><th>Arrives</th><th>Name</th><th>Role</th><th class="right">Here</th></tr>
            @foreach ($event->staff as $person)
                <tr><td>{{ $person->arrive_at ?? '' }}</td><td>{{ $person->name }}</td><td>{{ $person->role }}</td><td class="right"><span class="box"></span></td></tr>
            @endforeach
        </table>
    @endif

    <h2>Equipment</h2>
    @if ($event->equipment->isEmpty())
        <p class="muted">Nothing listed yet.</p>
    @else
        <table>
            <tr><th>Item</th><th class="right">Qty</th><th>From</th><th class="right">Loaded</th><th class="right">Back</th></tr>
            @foreach ($event->equipment as $piece)
                <tr>
                    <td>{{ $piece->item }}</td>
                    <td class="right">{{ $piece->quantity }}</td>
                    <td>{{ $piece->source === \App\Enums\CateringEquipmentSource::Rented ? 'Rented'.($piece->supplier ? ': '.$piece->supplier : '') : 'Our own' }}</td>
                    <td class="right"><span class="box"></span></td>
                    <td class="right">@if ($piece->returned_at) ✓ @else <span class="box"></span> @endif</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Timings</h2>
    @if (empty($event->schedule))
        <p class="muted">No timings yet.</p>
    @else
        <table>
            @foreach ($event->schedule as $step)
                <tr><td style="width: 14%;"><strong>{{ $step['time'] }}</strong></td><td>{{ $step['what'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</body>
</html>
