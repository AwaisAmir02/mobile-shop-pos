<?php

namespace App\Actions;

use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Collection;

/**
 * A bill that carries sales tax is a sales tax invoice: it gets the shop's
 * next tax invoice number (an unbroken 1, 2, 3... of its own, a cancelled one
 * keeps its number), and each line is given its share of the bill's tax.
 *
 * The tax itself is still worked out once for the whole bill (SalesTax,
 * FoodCharges); this only splits what was charged across the lines, by what
 * each line comes to after its share of the bill discount, so the lines add
 * up to the bill to the paisa. A food bill's service charge takes its own
 * share, which stays off the lines.
 *
 * Nothing is sent to any tax authority from here.
 */
class TaxInvoices
{
    /** @param  iterable<SaleItem>  $items  the sale's lines, just saved */
    public static function issue(Sale $sale, iterable $items): void
    {
        if ((float) $sale->tax_amount <= 0) {
            return;
        }

        $items = collect($items);
        $shares = self::shares($sale, $items);

        foreach ($items as $item) {
            $item->forceFill($shares[$item->id] ?? ['taxable_value' => 0, 'tax_amount' => 0])->save();
        }

        $last = Sale::withoutGlobalScopes()->where('shop_id', $sale->shop_id)->lockForUpdate()->max('tax_invoice_no');
        $sale->forceFill(['tax_invoice_no' => (int) $last + 1])->save();
    }

    public static function number(Sale $sale): ?string
    {
        return $sale->tax_invoice_no !== null ? 'STI-'.str_pad((string) $sale->tax_invoice_no, 6, '0', STR_PAD_LEFT) : null;
    }

    /**
     * Each line's value excluding tax and its tax: as saved, or worked out the
     * same way for a bill taxed before lines held their share.
     *
     * @return Collection<int, array{item: SaleItem, taxable_value: float, tax_amount: float}>
     */
    public static function lines(Sale $sale): Collection
    {
        $items = $sale->relationLoaded('items') ? $sale->items : $sale->items()->get();
        $stored = $items->every(fn (SaleItem $item) => $item->tax_amount !== null);
        $shares = $stored || (float) $sale->tax_amount <= 0 ? [] : self::shares($sale, $items);

        return $items->map(fn (SaleItem $item) => [
            'item' => $item,
            'taxable_value' => (float) ($stored ? $item->taxable_value : ($shares[$item->id]['taxable_value'] ?? $item->line_total)),
            'tax_amount' => (float) ($stored ? $item->tax_amount : ($shares[$item->id]['tax_amount'] ?? 0)),
        ])->values();
    }

    /**
     * @param  Collection<int, SaleItem>  $items
     * @return array<int, array{taxable_value: float, tax_amount: float}>  by line id
     */
    protected static function shares(Sale $sale, Collection $items): array
    {
        $nets = $items->mapWithKeys(fn (SaleItem $item) => [$item->id => max(0.0, (float) $item->line_total)])->all();
        $subtotal = array_sum($nets);
        $discount = min((float) $sale->discount_amount, $subtotal);
        $serviceCharge = max(0.0, (float) ($sale->service_charge ?? 0));

        $afterDiscount = self::split($nets, $discount, true);
        $taxable = array_sum($afterDiscount) + $serviceCharge;
        $buckets = $afterDiscount + ($serviceCharge > 0 ? ['service' => $serviceCharge] : []);
        $tax = $taxable > 0 ? self::split($buckets, (float) $sale->tax_amount, false) : [];
        $shares = [];

        foreach ($afterDiscount as $id => $net) {
            $lineTax = $tax[$id] ?? 0.0;
            $shares[$id] = ['taxable_value' => round($sale->tax_inclusive ? $net - $lineTax : $net, 2), 'tax_amount' => $lineTax];
        }

        return $shares;
    }

    /**
     * Splits $amount across $weights in proportion, to the paisa, with the
     * leftover paisas going to the largest remainders. $subtract returns each
     * weight less its share instead of the share.
     *
     * @param  array<int|string, float>  $weights
     * @return array<int|string, float>
     */
    protected static function split(array $weights, float $amount, bool $subtract): array
    {
        $total = array_sum($weights);
        $paisas = (int) round($amount * 100);

        if ($total <= 0 || $paisas <= 0) {
            return $subtract ? $weights : array_map(fn () => 0.0, $weights);
        }

        $shares = [];
        $remainders = [];

        foreach ($weights as $key => $weight) {
            $exact = $paisas * $weight / $total;
            $shares[$key] = (int) floor($exact);
            $remainders[$key] = $exact - $shares[$key];
        }

        arsort($remainders);

        foreach (array_slice(array_keys($remainders), 0, $paisas - array_sum($shares)) as $key) {
            $shares[$key]++;
        }

        $result = [];

        foreach ($weights as $key => $weight) {
            $result[$key] = $subtract ? round($weight - $shares[$key] / 100, 2) : $shares[$key] / 100;
        }

        return $result;
    }
}
