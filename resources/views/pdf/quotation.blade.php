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
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 4px 0; vertical-align: top; }
        .lines th { text-align: left; border-bottom: 1px solid #cbd5e1; font-size: 11px; color: #475569; }
        .lines td { border-bottom: 1px solid #f1f5f9; }
        .right, .lines th.right { text-align: right; }
        .totals td { padding: 2px 0; }
        .total td { font-weight: bold; border-top: 1px solid #cbd5e1; padding-top: 4px; }
        .terms { margin-top: 16px; font-size: 11px; color: #334155; line-height: 1.6; white-space: pre-line; }
    </style>
</head>
<body>
    @php($taxNumbers = collect(['NTN' => $shop->ntn, 'STRN' => $shop->strn])->filter()->map(fn ($v, $k) => $k.' '.$v)->implode(' · '))
    <table>
        <tr>
            <td>@if ($shop->branding_enabled && $shop->logoDataUri())<img src="{{ $shop->logoDataUri() }}" style="max-height: 40px; max-width: 160px; margin-bottom: 4px;">@endif<h1>{{ $shop->invoiceDisplayName() }}</h1><div class="muted">{{ $shop->invoiceAddress() ?? $shop->address }}{{ $shop->phone ? ' · '.$shop->phone : '' }}</div>@if ($taxNumbers !== '')<div class="muted" data-seller-tax-numbers>{{ $taxNumbers }}</div>@endif</td>
            <td class="right"><strong>{{ $quotation->kind->label() }} {{ $quotation->reference() }}</strong><br><span class="muted">{{ $quotation->quote_date->format('d M Y') }}</span>@if ($quotation->valid_until)<br><span class="muted">Valid until {{ $quotation->valid_until->format('d M Y') }}</span>@endif</td>
        </tr>
    </table>

    <p style="margin-top: 14px;">
        <strong>For:</strong> {{ $quotation->customer->business_name ?: $quotation->customer->name }}@if ($quotation->customer->business_name) ({{ $quotation->customer->contact_person ?: $quotation->customer->name }})@endif{{ $quotation->customer->phone ? ' · '.$quotation->customer->phone : '' }}
        @if ($line = $quotation->customer->taxNumbersLine())<br><span class="muted">{{ $line }}</span>@endif
    </p>

    <table class="lines">
        <thead><tr><th>Item</th><th class="right">Qty</th><th class="right">Rate</th><th class="right">Discount</th><th class="right">Amount</th></tr></thead>
        <tbody>
            @foreach ($quotation->lines as $line)
                <tr>
                    <td>{{ $line->description }}</td>
                    <td class="right">{{ $line->unit->amount($line->quantity) }}</td>
                    <td class="right">{{ $quotation->money($line->unit_price) }}</td>
                    <td class="right">{{ (float) $line->discount > 0 ? $quotation->money($line->discount) : '' }}</td>
                    <td class="right">{{ $quotation->money($line->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals" style="margin-top: 10px; width: 50%; margin-left: 50%;">
        <tr><td>Subtotal</td><td class="right">{{ $quotation->money($quotation->subtotal) }}</td></tr>
        @if ((float) $quotation->discount > 0)<tr><td>Discount</td><td class="right">- {{ $quotation->money($quotation->discount) }}</td></tr>@endif
        @if ($totals['tax_amount'] > 0)<tr data-quotation-tax><td>{{ \App\Support\SalesTax::label($shop, $totals['tax_rate'], $totals['tax_inclusive']) }}</td><td class="right">Rs {{ number_format($totals['tax_amount'], 2) }}</td></tr>@endif
        <tr class="total"><td>Total</td><td class="right" data-quotation-total>{{ $quotation->money($totals['total']) }}</td></tr>
    </table>

    @if ($quotation->note)<div class="terms">{{ $quotation->note }}</div>@endif
    @if ($quotation->terms)<div class="terms"><strong>Terms</strong><br>{{ $quotation->terms }}</div>@endif
    <div class="terms">This is a {{ mb_strtolower($quotation->kind->label()) }}, not a tax invoice.
        @if ($totals['tax_amount'] > 0)Sales tax is shown at our own rates today; the invoice charges it at the rates on the day it is issued.@endif
        @if ($quotation->currency)Prices are in {{ $quotation->currency->label() }}.@endif
    </div>
    <div class="powered-by">{{ config('branding.powered_by') }}</div>
</body>
</html>
