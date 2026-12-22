<?php

namespace App\Livewire\Concerns;

use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Support\PriceTiers;
use App\Support\Quantity;

/**
 * The lines of a booked order, shared by the order form and the rep's phone
 * screen so both price and save them the same way: each line is ordered in
 * pieces, packs or outer packs (level, as the register's sellAs), priced per
 * that level at the customer's own price (PriceTiers::priceFor), and saved
 * through SalesOrders::save in pieces.
 *
 * The component says whose order it is with customer().
 */
trait BooksOrderLines
{
    /**
     * @var array<int, array{product_id: int, name: string, quantity: string, level: string, packs: array<string, array{name: string, size: int}>,
     *     unit_price: string, price_tier: ?string, discount: string, unit: string}>
     */
    public array $lines = [];

    abstract protected function customer(): ?Customer;

    /** @return array<string, array{name: string, size: int}> the pack levels a product can be ordered in, size in pieces */
    protected static function packLevels(Product $product): array
    {
        return array_filter([
            PriceTiers::PACK => $product->hasPack() ? ['name' => (string) $product->pack_name, 'size' => (int) $product->pack_size] : null,
            PriceTiers::OUTER => $product->hasOuterPack() ? ['name' => (string) $product->outer_pack_name, 'size' => $product->outerPackPieces()] : null,
        ]);
    }

    /** An open order's lines, each back in the level it was booked in. */
    protected function loadOrderLines(SalesOrder $order): void
    {
        $this->lines = [];

        foreach ($order->lines as $line) {
            $packs = $line->product ? self::packLevels($line->product) : [];
            // The pack whose size it was saved with, in whole packs.
            $level = collect($packs)->search(fn (array $pack) => $line->pack_size === $pack['size'] && fmod((float) $line->quantity, $pack['size']) == 0.0)
                ?: PriceTiers::PIECE;
            $size = $packs[$level]['size'] ?? 1;
            $this->lines[] = [
                'product_id' => $line->product_id,
                'name' => $line->product_name,
                'quantity' => (string) ($size > 1 ? (float) $line->quantity / $size : $line->quantity),
                'level' => $level,
                'packs' => $packs,
                'unit_price' => (string) ($size > 1 ? round((float) $line->unit_price * $size, 2) : $line->unit_price),
                'price_tier' => $line->price_tier?->value,
                'discount' => (string) $line->discount,
                'unit' => $line->product?->unit->value ?? 'piece',
            ];
        }
    }

    /** Adds a product, by the pack when it has one; adding one already on the order adds one more of it. */
    public function add(int $productId): void
    {
        $product = Product::findOrFail($productId);

        foreach ($this->lines as $i => $line) {
            if ($line['product_id'] === $product->id) {
                $this->step($i, 1);
                $this->search = '';

                return;
            }
        }

        $packs = self::packLevels($product);
        $level = isset($packs[PriceTiers::PACK]) ? PriceTiers::PACK : PriceTiers::PIECE;
        $priced = PriceTiers::priceFor($product, $this->customer(), $level);

        $this->lines[] = [
            'product_id' => $product->id,
            'name' => $product->name,
            'quantity' => '1',
            'level' => $level,
            'packs' => $packs,
            'unit_price' => (string) $priced['price'],
            'price_tier' => $priced['tier']?->value,
            'discount' => '0',
            'unit' => $product->unit->value,
        ];
        $this->search = '';
    }

    /** One more or one fewer, never below one: remove() takes a line off. */
    public function step(int $i, int $by): void
    {
        if (! isset($this->lines[$i])) {
            return;
        }

        $quantity = is_numeric($this->lines[$i]['quantity']) ? (float) $this->lines[$i]['quantity'] : 0.0;
        $this->lines[$i]['quantity'] = (string) (0 + max(1.0, $quantity + $by));
    }

    /** Switches a line between pieces, packs and outer packs, at the customer's price for that level. */
    public function sellAs(int $i, string $level): void
    {
        $line = $this->lines[$i] ?? null;
        $product = $line ? Product::find($line['product_id']) : null;

        if ($product === null || ($level !== PriceTiers::PIECE && ! isset($line['packs'][$level]))) {
            return;
        }

        $priced = PriceTiers::priceFor($product, $this->customer(), $level);
        $this->lines[$i] = array_merge($line, ['level' => $level, 'unit_price' => (string) $priced['price'], 'price_tier' => $priced['tier']?->value]);
    }

    public function remove(int $i): void
    {
        unset($this->lines[$i]);
        $this->lines = array_values($this->lines);
    }

    /** Every line at the chosen customer's own price, after the customer changes. */
    protected function repriceLines(): void
    {
        $customer = $this->customer();

        foreach ($this->lines as $i => $line) {
            if (($product = Product::find($line['product_id'])) !== null) {
                $priced = PriceTiers::priceFor($product, $customer, $line['level']);
                $this->lines[$i]['unit_price'] = (string) $priced['price'];
                $this->lines[$i]['price_tier'] = $priced['tier']?->value;
            }
        }
    }

    /** The lines as SalesOrders::save takes them: quantity in pieces, price per piece. */
    protected function orderLines(): array
    {
        return array_map(function (array $line) {
            $pack = $line['packs'][$line['level']] ?? null;
            $size = $pack['size'] ?? 1;
            $quantity = is_numeric($line['quantity']) ? (float) $line['quantity'] * $size : 0;

            return [
                'product_id' => $line['product_id'],
                'quantity' => $quantity,
                'unit_price' => is_numeric($line['unit_price']) ? round((float) $line['unit_price'] / $size, 2) : 0,
                'price_tier' => $line['price_tier'],
                'discount' => is_numeric($line['discount']) ? (float) $line['discount'] : 0,
                'pack_name' => $size > 1 ? $pack['name'] : null,
                'pack_size' => $size > 1 ? $size : null,
            ];
        }, $this->lines);
    }

    /** What the order comes to, before any scheme added on delivery. */
    protected function orderTotal(): float
    {
        $total = 0.0;

        foreach ($this->orderLines() as $line) {
            $total += max(0.0, Quantity::money($line['unit_price'], $line['quantity']) - (float) $line['discount']);
        }

        return round($total, 2);
    }

    /** @return array<string, mixed> the line validation rules both screens use */
    protected static function lineRules(): array
    {
        return [
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
