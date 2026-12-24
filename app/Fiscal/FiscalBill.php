<?php

namespace App\Fiscal;

use App\Actions\TaxInvoices;
use App\Enums\SalePaymentMethod;
use App\Enums\TaxAuthority;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Shop;
use App\Services\Billing\Entitlements;
use App\Support\Quantity;
use Carbon\CarbonInterface;

/**
 * A taxed bill as every authority needs it: what was taxed excluding tax,
 * the tax, the rate the till charged, how it was paid, the buyer, and the
 * lines with their share of the tax (TaxInvoices). Delivery and tips are
 * not taxed, so they are left out; a food bill's service charge is taxed,
 * so it is a line of its own.
 */
final class FiscalBill
{
    /**
     * @param  list<array{code: string, name: string, quantity: float, hs_code: ?string, taxable: float, tax: float, product: ?\App\Models\Product}>  $lines
     */
    private function __construct(
        public readonly Sale $sale,
        public readonly Shop $shop,
        public readonly ?Customer $customer,
        public readonly string $number,
        public readonly CarbonInterface $issuedAt,
        public readonly float $taxable,
        public readonly float $tax,
        public readonly float $rate,
        public readonly float $discount,
        public readonly bool $paidByCard,
        public readonly bool $paidMixed,
        public readonly array $lines,
    ) {}

    public static function of(Sale $sale): self
    {
        $sale->loadMissing(['items.product', 'payments', 'customer', 'shop']);
        $lines = [];

        foreach (TaxInvoices::lines($sale) as $line) {
            $item = $line['item'];
            $lines[] = [
                'code' => (string) ($item->product?->barcode ?: ($item->product_id ? 'P'.$item->product_id : 'L'.$item->id)),
                'name' => mb_substr((string) $item->product_name, 0, 150),
                'quantity' => (float) Quantity::plain($item->quantity),
                'hs_code' => $item->product?->hs_code,
                'taxable' => round($line['taxable_value'], 2),
                'tax' => round($line['tax_amount'], 2),
                'product' => $item->product,
            ];
        }

        $tax = round((float) $sale->tax_amount, 2);
        $lineTax = round(array_sum(array_column($lines, 'tax')), 2);
        $serviceCharge = round((float) $sale->service_charge, 2);

        // The service charge carries the rest of the tax (TaxInvoices keeps its share off the lines).
        if ($serviceCharge > 0) {
            $serviceTax = round($tax - $lineTax, 2);
            $lines[] = [
                'code' => 'SERVICE', 'name' => 'Service charge', 'quantity' => 1.0, 'hs_code' => null,
                'taxable' => round($sale->tax_inclusive ? $serviceCharge - $serviceTax : $serviceCharge, 2), 'tax' => $serviceTax, 'product' => null,
            ];
        }

        $payments = $sale->payments->reject(fn (SalePayment $p) => $p->payment_method === SalePaymentMethod::TaxWithheld);
        $byCard = $payments->filter(fn (SalePayment $p) => $p->shop_account_id !== null || $p->payment_method === SalePaymentMethod::Account);

        return new self(
            sale: $sale,
            shop: $sale->shop,
            customer: $sale->customer,
            number: $sale->invoiceNumber(),
            issuedAt: $sale->created_at->copy()->timezone(Entitlements::TIMEZONE),
            taxable: round(array_sum(array_column($lines, 'taxable')), 2),
            tax: $tax,
            rate: round((float) $sale->tax_rate, 2),
            discount: round((float) $sale->discount_amount, 2),
            paidByCard: $byCard->isNotEmpty() && $byCard->count() === $payments->count(),
            paidMixed: $byCard->isNotEmpty() && $byCard->count() < $payments->count(),
            lines: $lines,
        );
    }

    public function total(): float
    {
        return round($this->taxable + $this->tax, 2);
    }

    /** The tax was charged at the card rate: the bill was paid (at least in part) into one of the shop's accounts. */
    public function digital(): bool
    {
        return $this->paidByCard || $this->paidMixed;
    }

    /** An NTN as the authorities want it: digits only, without the check digit after a hyphen. */
    public static function ntn(?string $ntn): string
    {
        $ntn = strtoupper(trim((string) $ntn));
        $ntn = preg_replace('/^S/', '', $ntn);

        return preg_replace('/\D/', '', explode('-', $ntn)[0]) ?? '';
    }

    public static function digits(?string $value): string
    {
        return preg_replace('/\D/', '', (string) $value) ?? '';
    }

    public function buyerName(): string
    {
        return $this->customer?->name ?: 'Walk-in customer';
    }

    /** The authority this bill's number belongs to. */
    public static function verifyLink(TaxAuthority $authority, string $number, array $extra = []): ?string
    {
        return match ($authority) {
            TaxAuthority::Pra => config('tax_authorities.pra.verify').rawurlencode($number),
            TaxAuthority::Kpra => config('tax_authorities.kpra.verify').'?'.http_build_query(['pos_id' => $extra['pos_id'] ?? '', 'invoice_no' => $number]),
            default => null,
        };
    }
}
