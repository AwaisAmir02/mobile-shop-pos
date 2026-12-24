<?php

namespace App\Printing;

use App\Actions\TaxInvoices;
use App\Enums\FoodItemStatus;
use App\Enums\TaxAuthority;
use App\Fiscal\FiscalPrint;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Printer;
use App\Models\Sale;
use App\Services\Billing\Entitlements;
use App\Support\Quantity;
use Illuminate\Support\Collection;

/**
 * What the print agent prints (Food group P2): a kitchen ticket for one
 * station's lines of a send, and the customer's bill, laid out for the
 * printer's paper width. The browser-printed pages (FoodPrintService) show
 * the same facts; this is their ESC/POS form. The bill shows the shop's own
 * tax rate and label only, like the browser bill.
 */
final class TicketRenderer
{
    /** @param  Collection<int, FoodOrderItem>  $lines */
    public static function ticket(FoodOrder $order, int $kot, string $station, Collection $lines, Printer $printer): string
    {
        $p = new EscPos($printer->columns());
        $p->bold()->large()->line(mb_strimwidth($order->label(), 0, intdiv($printer->columns(), 2)))->large(false)->bold(false);
        $p->line('Ticket '.$kot.' - '.$order->order_type->label().' - '.now(Entitlements::TIMEZONE)->format('d M g:i a'));

        if ($order->waiter) {
            $p->line('By '.$order->waiter->name);
        }

        $p->rule()->bold()->line(mb_strtoupper($station))->bold(false);

        foreach ($lines as $line) {
            $p->bold()->large()->wrapped(Quantity::plain($line->quantity).' x '.$line->name, intdiv($printer->columns(), 2))->large(false)->bold(false);

            if ($line->modifiers) {
                $p->wrapped('   '.$line->modifierText());
            }

            if ($line->note) {
                $p->bold()->wrapped('   ** '.$line->note.' **')->bold(false);
            }

            if ($line->status === FoodItemStatus::Void) {
                $p->bold()->line('   VOID: '.$line->void_reason)->bold(false);
            }
        }

        return $p->feed(3)->cut()->bytes();
    }

    public static function receipt(Sale $sale, Printer $printer): string
    {
        $sale->loadMissing('items');
        $shop = $sale->shop;
        $p = new EscPos($printer->columns());
        $p->center()->bold()->large()->line(mb_strimwidth($shop->invoiceDisplayName(), 0, intdiv($printer->columns(), 2)))->large(false)->bold(false);

        foreach (array_filter([$shop->invoiceAddress() ?? $shop->address, $shop->phone]) as $line) {
            $p->wrapped((string) $line);
        }

        $p->left()->rule()->pair($sale->invoiceNumber(), $sale->created_at->timezone(Entitlements::TIMEZONE)->format('d M Y g:i a'));

        if ($taxInvoiceNo = TaxInvoices::number($sale)) {
            $p->line('Tax invoice '.$taxInvoiceNo);
        }

        if ($sale->fiscal_invoice_no && $sale->fiscal_authority) {
            $p->line($sale->fiscal_authority->label().' invoice '.$sale->fiscal_invoice_no);
        }

        $p->rule();

        foreach ($sale->items as $item) {
            $p->pair(Quantity::plain($item->quantity).' x '.$item->product_name, number_format((float) $item->line_total, 2));
        }

        $p->rule()->pair('Subtotal', number_format((float) $sale->subtotal, 2));

        foreach ([
            'Discount' => -(float) $sale->discount_amount,
            'Service charge' => (float) $sale->service_charge,
            'Delivery' => (float) $sale->delivery_charge,
            'Tip' => (float) $sale->tip_amount,
        ] as $label => $amount) {
            if (round($amount, 2) != 0.0) {
                $p->pair($label, number_format($amount, 2));
            }
        }

        if ((float) $sale->tax_amount > 0) {
            $rate = rtrim(rtrim(number_format((float) $sale->tax_rate, 2), '0'), '.');
            $p->pair('Sales tax '.$rate.'%'.($sale->tax_inclusive ? ' (included)' : '').($shop->sales_tax_authority ? ' - '.$shop->sales_tax_authority : ''), number_format((float) $sale->tax_amount, 2));
        }

        $p->bold()->pair('TOTAL', 'Rs '.number_format((float) $sale->total, 2))->bold(false);
        $p->pair('Paid', number_format($sale->amountPaid(), 2));

        if ($sale->amountDue() > 0) {
            $p->pair('Due', number_format($sale->amountDue(), 2));
        }

        if ($sale->fiscal_invoice_no && $sale->fiscal_authority) {
            $p->rule()->center();

            if ($sale->fiscal_authority === TaxAuthority::Fbr) {
                $p->image(resource_path(FiscalPrint::FBR_LOGO), 160);
            }

            $p->qr((string) ($sale->fiscal_qr ?: $sale->fiscal_invoice_no))->line()->left();

            if (FiscalPrint::isTest($sale)) {
                $p->center()->line('Sandbox test: not a fiscal invoice')->left();
            }
        }

        return $p->rule()->center()->line('Thank you!')->wrapped(config('branding.powered_by'))->left()->feed(3)->cut()->bytes();
    }

    public static function test(Printer $printer): string
    {
        $p = new EscPos($printer->columns());

        return $p->center()->bold()->large()->line('Test print')->large(false)->bold(false)
            ->line($printer->name)->line(now(Entitlements::TIMEZONE)->format('d M Y g:i a'))
            ->left()->rule()->line(str_repeat('0123456789', (int) ceil($printer->columns() / 10)))->feed(3)->cut()->bytes();
    }
}
