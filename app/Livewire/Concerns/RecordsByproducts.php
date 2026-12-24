<?php

namespace App\Livewire\Concerns;

use App\Models\Product;
use App\Support\Byproducts;
use Illuminate\Support\Collection;

/**
 * A factory's completion form that also records what else came out of the
 * run (App\Support\Byproducts): rows of product, quantity and value per unit.
 * Shown open once a row is added; none is the usual case.
 */
trait RecordsByproducts
{
    /** @var list<array{product_id: string, quantity: string, value: string}> */
    public array $byproducts = [];

    public function addByproduct(): void
    {
        if (count($this->byproducts) < Byproducts::MAX) {
            $this->byproducts[] = ['product_id' => '', 'quantity' => '', 'value' => ''];
        }
    }

    public function removeByproduct(int $index): void
    {
        unset($this->byproducts[$index]);
        $this->byproducts = array_values($this->byproducts);
    }

    /** Choosing one fills in its last cost as the value, still changeable. */
    public function updatedByproducts(mixed $value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key), 2, null);

        if ($field === 'product_id' && isset($this->byproducts[(int) $index]) && $this->byproducts[(int) $index]['value'] === '') {
            $cost = Product::find((int) $value)?->cost_price;
            $this->byproducts[(int) $index]['value'] = $cost !== null && (float) $cost > 0 ? (string) (0 + $cost) : '';
        }
    }

    /** @return Collection<int, Product> what a by-product can be */
    protected function byproductChoices(?int $mainProductId): Collection
    {
        return Product::query()->whereNull('archived_at')->when($mainProductId, fn ($q) => $q->whereKeyNot($mainProductId))
            ->orderBy('name')->limit(500)->get(['id', 'name', 'unit']);
    }
}
