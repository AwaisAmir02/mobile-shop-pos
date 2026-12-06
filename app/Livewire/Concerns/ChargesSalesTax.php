<?php

namespace App\Livewire\Concerns;

use App\Support\SalesTax;
use Illuminate\Support\Facades\Auth;

/**
 * The register's sales tax (Company group P1): with the shop's sales tax on
 * (Settings > Sales tax), every bill rung up carries it at the shop's rate,
 * the card rate when it is paid into one of the shop's accounts. The preview
 * here and CreateSale (salesTax: true) both ask App\Support\SalesTax, on what
 * the lines come to after the invoice discount; delivery charges stay
 * outside it. An exchange is settled on the spot against the old bill and
 * carries none.
 *
 * Needs PicksPaymentMethod (the "Paid by" choice sets the rate) and the
 * register's subtotal() and $invoiceDiscount.
 */
trait ChargesSalesTax
{
    /**
     * Whether this bill carries the shop's sales tax. A food or school shop's tax belongs to its
     * food bills and fee vouchers (Food setup), so its register stays as it was.
     */
    public function chargesSalesTax(): bool
    {
        $shop = Auth::user()?->shop;

        return $shop !== null && $shop->sales_tax_enabled && ! $shop->isFood() && ! $shop->isEducation() && $this->exchangeSaleId === null;
    }

    /** @return array{tax_amount: float, tax_rate: ?float, tax_inclusive: bool, added: float} */
    public function salesTaxPreview(): array
    {
        $shop = Auth::user()?->shop;

        if (! $this->chargesSalesTax()) {
            return SalesTax::none();
        }

        [$method, $accountId] = $this->chosenPaymentMethod();
        $subtotal = $this->subtotal();

        return SalesTax::compute($shop, $subtotal - min((float) $this->invoiceDiscount, $subtotal), $method, $accountId);
    }

    /** What the tax adds to the bill: nothing when prices already include it. */
    public function salesTaxAdded(): float
    {
        return $this->salesTaxPreview()['added'];
    }

    public function salesTaxLabel(): string
    {
        $tax = $this->salesTaxPreview();

        return SalesTax::label(Auth::user()->shop, $tax['tax_rate'], $tax['tax_inclusive']);
    }
}
