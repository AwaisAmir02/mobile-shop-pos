<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $sale->invoiceNumber() }}</title>
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            color: #1e293b;
            font-size: 12px;
            margin: 0;
            padding: 24px;
        }
        .header {
            width: 100%;
            border-bottom: 2px solid #0033a9;
            padding-bottom: 12px;
            margin-bottom: 16px;
        }
        .shop-name {
            font-size: 20px;
            font-weight: bold;
            color: #022157;
        }
        .shop-meta {
            font-size: 10px;
            color: #64748b;
            margin-top: 2px;
        }
        .invoice-title {
            font-size: 16px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
        }
        .invoice-meta {
            font-size: 10px;
            color: #64748b;
            margin-top: 4px;
        }
        table.layout { width: 100%; }
        table.layout td { vertical-align: top; }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-top: 16px;
        }
        table.items th {
            text-align: left;
            font-size: 9px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
            background: #f1f5f9;
            padding: 6px 8px;
            border-bottom: 1px solid #cbd5e1;
        }
        table.items td {
            padding: 6px 8px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 11px;
        }
        .text-right { text-align: right; }
        .totals {
            width: 55%;
            margin-left: 45%;
            margin-top: 10px;
        }
        .totals td {
            padding: 4px 8px;
            font-size: 11px;
        }
        .totals .total-row td {
            font-size: 15px;
            font-weight: bold;
            border-top: 2px solid #0033a9;
            padding-top: 8px;
        }
        .footer {
            margin-top: 32px;
            text-align: center;
            font-size: 10px;
            color: #94a3b8;
        }
        .powered-by {
            margin-top: 4px;
            font-size: 9px;
            color: #cbd5e1;
        }
        .item-note {
            font-size: 8px;
            color: #64748b;
        }
        .overridden-hint {
            display: block;
            font-size: 8px;
            color: #d65002;
        }
        .watermark {
            position: fixed;
            top: 260px;
            left: 60px;
            font-size: 64px;
            font-weight: bold;
            color: #ef4444;
            opacity: 0.25;
            transform: rotate(-25deg);
            z-index: 100;
        }
        table.bill-to { margin-bottom: 4px; }
        .bill-to-label {
            font-size: 9px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
        }
        .bill-to-name {
            font-size: 13px;
            font-weight: bold;
            color: #022157;
            margin-top: 2px;
        }
        .totals.account { margin-top: 14px; }
        .account-note {
            font-size: 8px;
            color: #94a3b8;
            text-align: right;
        }
    </style>
</head>
<body>
    @if ($sale->isCancelled())
        <div class="watermark">CANCELLED</div>
    @endif
    <table class="layout header">
        <tr>
            <td>
                @include('pdf.partials.branded-shop-name', ['shop' => $sale->shop])
                @if ($sale->shop->phone)
                    <div class="shop-meta">
                        {{ $sale->shop->phone }}
                    </div>
                @endif
                @if ($sellerTax = collect([$sale->shop->ntn ? 'NTN '.$sale->shop->ntn : null, $sale->shop->strn ? 'STRN '.$sale->shop->strn : null])->filter()->implode(' · '))
                    <div class="shop-meta" data-seller-tax>{{ $sellerTax }}</div>
                @endif
            </td>
            <td class="text-right">
                {{-- A bill carrying the shop's sales tax is a sales tax invoice; rates only, nothing is filed anywhere. --}}
                <div class="invoice-title">{{ (float) $sale->tax_amount > 0 && ! $sale->shop->isFood() ? 'Sales Tax Invoice' : 'Invoice' }}</div>
                <div class="invoice-meta">{{ $sale->invoiceNumber() }}</div>
                @if ($taxInvoiceNo = \App\Actions\TaxInvoices::number($sale))
                    <div class="invoice-meta" data-tax-invoice-no>Tax invoice {{ $taxInvoiceNo }}</div>
                @endif
                @if (! empty($fiscal))
                    <div class="invoice-meta" data-fiscal-no>{{ $fiscal['authority'] }} invoice {{ $fiscal['number'] }}{{ $fiscal['test'] ? ' (sandbox test)' : '' }}</div>
                @endif
                <div class="invoice-meta">{{ $sale->created_at->format('d M Y, h:i A') }}</div>
            </td>
        </tr>
    </table>

    @php
        $hasItemDiscounts = $sale->items->contains(fn ($item) => (float) $item->discount_amount > 0);
        // Wholesale businesses and companies bill another business, and a sales tax invoice names its buyer:
        // who it is, and where their account stands.
        $salesTaxed = (float) $sale->tax_amount > 0 && ! $sale->shop->isFood();
        $billTo = ($sale->shop->billsBusinesses() || $salesTaxed) && $sale->customer_id ? $sale->customer : null;
    @endphp

    @if ($billTo)
        <table class="layout bill-to">
            <tr>
                <td>
                    <div class="bill-to-label">Bill to</div>
                    <div class="bill-to-name">{{ $billTo->business_name ?: $billTo->name }}</div>
                    @if ($billTo->business_name)
                        <div class="shop-meta">{{ $billTo->contact_person ?: $billTo->name }}</div>
                    @endif
                    @if ($phones = collect([$billTo->phone, $billTo->phone_2])->filter()->implode(' · '))
                        <div class="shop-meta">{{ $phones }}</div>
                    @endif
                    @if ($place = collect([$billTo->address, $billTo->area])->filter()->implode(', '))
                        <div class="shop-meta">{{ $place }}</div>
                    @endif
                    @if ($taxLine = collect([$billTo->taxNumbersLine(), $billTo->province?->label()])->filter()->implode(' · '))
                        <div class="shop-meta">{{ $taxLine }}</div>
                    @endif
                </td>
                @if ($sale->due_date && ! $sale->isCancelled())
                    <td class="text-right">
                        <div class="bill-to-label">Payment due by {{ $sale->due_date->format('d M Y') }}</div>
                    </td>
                @endif
            </tr>
        </table>
    @endif
    @if ($sale->transport)
        <div class="shop-meta" data-invoice-transport>Sent by {{ $sale->transport->summary() }}</div>
    @endif
    <table class="items">
        <thead>
            <tr>
                <th>Item</th>
                <th class="text-right">Qty</th>
                <th class="text-right">Unit Price</th>
                @if ($hasItemDiscounts)
                    <th class="text-right">Discount</th>
                @endif
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($sale->items as $item)
                <tr>
                    <td>
                        {{ $item->product_name }}
                        @if ($item->serial_number || $item->pta_status)
                            <div class="item-note">{{ collect([$item->serial_number ? 'IMEI '.$item->serial_number : null, $item->pta_status?->label()])->filter()->implode(' · ') }}</div>
                        @endif
                        @if ($promotionNote = $item->promotionNote())
                            <div class="item-note">{{ $promotionNote }}</div>
                        @endif
                        @if ($item->hasWarranty())
                            <div class="item-note">{{ $item->warranty_months }}-month {{ strtolower($item->warranty_type?->label() ?? 'warranty') }}, until {{ $item->warrantyEndsOn($sale->created_at)->format('d M Y') }}</div>
                        @endif
                    </td>
                    <td class="text-right">
                        {{ $item->unit->amount($item->quantity) }}
                        @if ($packLabel = $item->packLabel())
                            <div class="item-note">{{ $packLabel }}</div>
                        @endif
                    </td>
                    <td class="text-right">
                        Rs {{ number_format($item->unit_price, 2) }}
                        @if ($item->wasPriceOverridden())
                            <span class="overridden-hint">overridden</span>
                        @endif
                    </td>
                    @if ($hasItemDiscounts)
                        <td class="text-right">{{ (float) $item->discount_amount > 0 ? 'Rs '.number_format($item->discount_amount, 2) : '—' }}</td>
                    @endif
                    <td class="text-right">Rs {{ number_format($item->line_total, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if (! empty($taxLines))
        @include('pdf.partials.invoice-tax-lines')
    @endif

    <table class="totals">
        <tr>
            <td>Subtotal</td>
            <td class="text-right">Rs {{ number_format($sale->subtotal, 2) }}</td>
        </tr>
        @if ((float) $sale->discount_amount > 0)
            <tr>
                <td>Discount</td>
                <td class="text-right">Rs {{ number_format($sale->discount_amount, 2) }}</td>
            </tr>
        @endif
        @if ($salesTaxed)
            <tr data-sales-tax>
                <td>{{ \App\Support\SalesTax::label($sale->shop, $sale->tax_rate !== null ? (float) $sale->tax_rate : null, (bool) $sale->tax_inclusive) }}</td>
                <td class="text-right">{{ $sale->tax_inclusive ? '' : '+ ' }}Rs {{ number_format($sale->tax_amount, 2) }}</td>
            </tr>
        @endif
@if ((float) $sale->delivery_charge > 0)
            <tr>
                <td>Delivery charge</td>
                <td class="text-right">Rs {{ number_format($sale->delivery_charge, 2) }}</td>
            </tr>
@endif
        <tr class="total-row">
            <td>Total</td>
            <td class="text-right">Rs {{ number_format($sale->total, 2) }}</td>
        </tr>
        @if ($sale->currency)
            <tr class="total-row">
                <td>Amount in {{ $sale->currency->value }}</td>
                <td class="text-right">{{ $sale->currency->format($sale->foreign_total) }}</td>
            </tr>
            <tr>
                <td colspan="2">Booked at Rs {{ rtrim(rtrim(number_format((float) $sale->exchange_rate, 4), '0'), '.') }} per {{ $sale->currency->value }}. Export of services: no sales tax charged.</td>
            </tr>
        @endif
        @if (! $sale->isCancelled() && ($returned = $sale->returnedValue()) > 0)
            <tr>
                <td>Returned</td>
                <td class="text-right">- Rs {{ number_format($returned, 2) }}</td>
            </tr>
        @endif
        <tr>
            <td>Paid</td>
            <td class="text-right">Rs {{ number_format($sale->amountPaid(), 2) }}</td>
        </tr>
        @if ($sale->amountDue() > 0)
            <tr>
                <td>Due</td>
                <td class="text-right">Rs {{ number_format($sale->amountDue(), 2) }}</td>
            </tr>
        @endif
    </table>

    @if ($billTo && ! $sale->isCancelled())
        @php
            // As on the customer's page and the Udhaar list, on the day this is printed.
            $owedNow = \App\Support\CustomerDuesStatement::for($billTo)->total();
            $thisBill = $sale->amountDue();
        @endphp
        <table class="totals account">
            <tr>
                <td>Previous balance</td>
                <td class="text-right">Rs {{ number_format($owedNow - $thisBill, 2) }}</td>
            </tr>
            <tr>
                <td>This bill</td>
                <td class="text-right">Rs {{ number_format($thisBill, 2) }}</td>
            </tr>
            <tr class="total-row">
                <td>Total balance</td>
                <td class="text-right">Rs {{ number_format($owedNow, 2) }}</td>
            </tr>
            <tr>
                <td colspan="2" class="account-note">Balance as of {{ now('Asia/Karachi')->format('d M Y') }}</td>
            </tr>
        </table>
    @endif

    @php($schedule = $sale->isCancelled() ? null : \App\Support\InstallmentSchedule::for($sale))
    @if ($schedule)
        <table class="totals">
            <tr class="total-row"><td colspan="2">Instalment plan</td></tr>
            @foreach ($schedule->rows() as $row)
                <tr>
                    <td>{{ $row['sequence'] }}. {{ $row['due_date']->format('d M Y') }}{{ $row['status'] === 'paid' ? ' (paid)' : '' }}</td>
                    <td class="text-right">Rs {{ number_format($row['amount'], 2) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <div class="footer">
        @if (! empty($fiscal))
            <div data-fiscal-qr>
                @if ($fiscal['logo'])
                    <img src="{{ $fiscal['logo'] }}" alt="FBR Digital Invoicing System" style="width: 25.4mm; height: 25.4mm;" data-fbr-logo>
                @endif
                <img src="{{ $fiscal['qr'] }}" alt="Verify {{ $fiscal['number'] }}" style="width: {{ $fiscal['qr_mm'] }}mm; height: {{ $fiscal['qr_mm'] }}mm;">
                @if ($fiscal['test'])
                    <div>Sandbox test: not a fiscal invoice</div>
                @endif
            </div>
        @endif
        Thank you for your business!
        @if ($sale->user)
            &middot; Served by {{ $sale->user->name }}
        @endif
        <div class="powered-by">{{ config('branding.powered_by') }}</div>
    </div>
</body>
</html>
