<?php

namespace App\Livewire\Concerns;

use App\Support\Quantity;
use App\Support\ScaleBarcode;
use Illuminate\Support\Facades\Auth;

/**
 * The register reading a weighing scale's label (App\Support\ScaleBarcode):
 * the item goes in the cart with the weight on the label. Asked only when a
 * scan matches no product's barcode exactly. The component supplies
 * cartLineFor() and quantityLimitFor().
 */
trait ScansScaleLabels
{
    /** @return bool whether the code was one of this shop's scale labels */
    protected function addScaleLabel(string $code): bool
    {
        $shop = Auth::user()->shop;
        $label = $shop?->canReadScaleLabels() ? ScaleBarcode::read($shop, $code) : null;

        if ($label === null) {
            return false;
        }

        $product = $label['product'];
        $this->search = '';
        $this->dispatch('focus-scan');
        $quantity = Quantity::add($this->cart[$product->id]['quantity'] ?? 0, $label['quantity']);
        $limit = $this->quantityLimitFor($product);

        if (Quantity::compare($quantity, $limit) > 0) {
            $this->toastError('Only '.$product->unit->amount($limit).' of '.$product->name.' in stock.');

            return true;
        }

        if (isset($this->cart[$product->id])) {
            $this->cart[$product->id]['quantity'] = $quantity;
        } else {
            $this->cart[$product->id] = $this->cartLineFor($product, $quantity);
        }

        $this->toastSuccess($product->name.': '.$product->unit->amount($label['quantity']).' added.');

        return true;
    }
}
