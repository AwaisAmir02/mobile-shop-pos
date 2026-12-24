{{--
    A food bill (Food group P1) for an 80mm thermal printer, printed from the browser.
    Sales tax shows the shop's own rate and label only: this is not a tax authority's
    invoice and carries no authority's invoice number or QR code.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $sale->invoiceNumber() }}</title>
    <style>
        @page { size: 80mm auto; margin: 3mm; }
        body { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; color: #000; margin: 0; width: 74mm; }
        .center { text-align: center; }
        h1 { font-size: 16px; margin: 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .rule { border-top: 1px dashed #000; margin: 6px 0; }
        .mods { padding-left: 10px; font-size: 11px; }
        .total { font-size: 15px; font-weight: bold; }
        .small { font-size: 10px; }
        .no-print { margin: 8px 0; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body onload="window.print()">
    <div class="no-print"><button onclick="window.print()">Print</button></div>
    <div class="center">
        <h1>{{ $shop->invoiceDisplayName() }}</h1>
        @if ($address = $shop->invoiceAddress() ?? $shop->address)<div>{{ $address }}</div>@endif
        @if ($shop->phone)<div>{{ $shop->phone }}</div>@endif
    </div>
    <div class="rule"></div>
    @if ($taxInvoiceNo = \App\Actions\TaxInvoices::number($sale))
        <div class="row" data-tax-invoice-no><span>Tax invoice {{ $taxInvoiceNo }}</span></div>
    @endif
    @if (! empty($fiscal))
        <div class="row" data-fiscal-no><span>{{ $fiscal['authority'] }} invoice {{ $fiscal['number'] }}</span></div>
    @endif
    <div class="row"><span>{{ $sale->invoiceNumber() }}</span><span>{{ $sale->created_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M Y g:i a') }}</span></div>
    @if ($order)
        <div class="row"><span>{{ $order->label() }}</span><span>{{ $order->waiter?->name }}</span></div>
    @endif
    <div class="rule"></div>
    @foreach ($sale->items as $item)
        <div class="row"><span>{{ \App\Support\Quantity::plain($item->quantity) }} × {{ $item->product_name }}</span><span>{{ number_format((float) $item->line_total, 2) }}</span></div>
    @endforeach
    <div class="rule"></div>
    <div class="row"><span>Subtotal</span><span>{{ number_format((float) $sale->subtotal, 2) }}</span></div>
    @if ((float) $sale->discount_amount > 0)<div class="row"><span>Discount</span><span>-{{ number_format((float) $sale->discount_amount, 2) }}</span></div>@endif
    @if ((float) $sale->service_charge > 0)<div class="row"><span>Service charge</span><span>{{ number_format((float) $sale->service_charge, 2) }}</span></div>@endif
    @if ((float) $sale->tax_amount > 0)
        <div class="row"><span>Sales tax {{ rtrim(rtrim(number_format((float) $sale->tax_rate, 2), '0'), '.') }}%{{ $sale->tax_inclusive ? ' (included)' : '' }}{{ $shop->sales_tax_authority ? ' · '.$shop->sales_tax_authority : '' }}</span><span>{{ number_format((float) $sale->tax_amount, 2) }}</span></div>
    @endif
    @if ((float) $sale->delivery_charge > 0)<div class="row"><span>Delivery</span><span>{{ number_format((float) $sale->delivery_charge, 2) }}</span></div>@endif
    @if ((float) $sale->tip_amount > 0)<div class="row"><span>Tip</span><span>{{ number_format((float) $sale->tip_amount, 2) }}</span></div>@endif
    <div class="row total"><span>Total</span><span>Rs {{ number_format((float) $sale->total, 2) }}</span></div>
    <div class="row"><span>Paid</span><span>{{ number_format($sale->amountPaid(), 2) }}</span></div>
    @if ($sale->amountDue() > 0)<div class="row"><span>Due</span><span>{{ number_format($sale->amountDue(), 2) }}</span></div>@endif
    @if (! empty($fiscal))
        <div class="rule"></div>
        <div class="center" data-fiscal-qr>
            @if ($fiscal['logo'])<img src="{{ $fiscal['logo'] }}" alt="FBR Digital Invoicing System" style="width: 25.4mm; height: 25.4mm;">@endif
            <img src="{{ $fiscal['qr'] }}" alt="Verify {{ $fiscal['number'] }}" style="width: {{ $fiscal['qr_mm'] }}mm; height: {{ $fiscal['qr_mm'] }}mm;">
            @if ($fiscal['test'])<div class="small">Sandbox test: not a fiscal invoice</div>@endif
        </div>
    @endif
    <div class="rule"></div>
    <div class="center small">Thank you!</div>
    <div class="center small">{{ config('branding.powered_by') }}</div>
</body>
</html>
