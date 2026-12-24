<?php

namespace App\Livewire\Concerns;

use App\Actions\Recipes;
use App\Enums\RecipeOwner;
use App\Models\Product;
use App\Models\ServiceItem;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The products a service uses up each time (optional), on the service form:
 * rows of product and quantity, saved as the service's recipe
 * (RecipeOwner::ServiceItem) and taken from stock when the service is billed.
 */
trait EditsServiceProducts
{
    /** @var list<array{product_id: string, quantity: string}> */
    public array $productsUsed = [];

    protected function loadProductsUsed(?ServiceItem $service): void
    {
        $this->productsUsed = $service
            ? $service->productsUsed()->get()->map(fn ($line) => ['product_id' => (string) $line->product_id, 'quantity' => Quantity::plain($line->quantity)])->all()
            : [];
    }

    public function addProductUsed(): void
    {
        $this->productsUsed[] = ['product_id' => '', 'quantity' => ''];
    }

    public function removeProductUsed(int $i): void
    {
        unset($this->productsUsed[$i]);
        $this->productsUsed = array_values($this->productsUsed);
    }

    /** Saves the rows for $service; a bad row is reported against its own fields. */
    protected function saveProductsUsed(ServiceItem $service): void
    {
        try {
            Recipes::save(Auth::user()->shop_id, RecipeOwner::ServiceItem, $service->id, $this->productsUsed);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [str_replace('recipe.', 'productsUsed.', $key) => $messages])->all());
        }
    }

    /** What the rows as typed would cost at each product's latest price, for the form. */
    public function productsUsedCost(): float
    {
        $ids = collect($this->productsUsed)->pluck('product_id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        $products = $ids === [] ? collect() : Product::query()->whereIn('id', $ids)->get()->keyBy('id');

        return round(collect($this->productsUsed)->sum(function (array $row) use ($products) {
            $product = $products[(int) $row['product_id']] ?? null;

            return $product && is_numeric($row['quantity']) ? Quantity::money(Recipes::lastCost($product) ?? 0, $row['quantity']) : 0;
        }), 2);
    }
}
