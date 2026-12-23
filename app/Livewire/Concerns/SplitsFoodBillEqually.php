<?php

namespace App\Livewire\Concerns;

use App\Actions\FoodEqualSplits;
use App\Models\FoodOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Split equally, in the bill dialog on a food order (food-orders.show),
 * beside split by items (BillsFoodOrder): how many people, one discount and
 * tip for the bill, and how each part is paid. Every figure shown is
 * FoodEqualSplits::preview, what the bill is made with.
 *
 * Guards: the route (food-orders), as for billing by items.
 */
trait SplitsFoodBillEqually
{
    /** @var array{parts: string, discount: string, tip: string, methods: list<string>}|null null: billing by items */
    public ?array $equal = null;

    public function splitEqually(): void
    {
        $method = $this->shares[0]['method'] ?? FoodEqualSplits::CASH;
        $this->equal = ['parts' => '2', 'discount' => '', 'tip' => '', 'methods' => [$method, $method]];
        $this->resetErrorBag();
    }

    public function splitByItems(): void
    {
        $this->equal = null;
        $this->resetErrorBag();
    }

    /** A new number of people: each part keeps its way of paying, a new one starts as the first's. */
    public function updatedEqual(mixed $value, string $key): void
    {
        if ($key !== 'parts' || $this->equal === null) {
            return;
        }

        $parts = max(2, min(FoodEqualSplits::MAX_PARTS, (int) $value));
        $methods = $this->equal['methods'];
        $this->equal['methods'] = array_map(fn (int $i) => $methods[$i] ?? ($methods[0] ?? FoodEqualSplits::CASH), range(0, $parts - 1));
    }

    public function billEqually(): void
    {
        $this->resetErrorBag();

        try {
            $sale = FoodEqualSplits::bill($this->order(), (int) $this->equal['parts'], $this->equal['methods'], (float) ($this->equal['discount'] ?: 0),
                (float) ($this->equal['tip'] ?: 0), Auth::id());
        } catch (ValidationException $e) {
            // The share's own keys (FoodOrders::bill) are shown under the split's fields.
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [str_starts_with($k, 'shares.') ? 'equal.parts' : $k => $m])->all());

            return;
        }

        $parts = (int) $this->equal['parts'];
        $this->billedSaleIds = [$sale->id];
        $this->equal = null;
        $this->toastSuccess('Billed, split '.$parts.' ways.');
    }

    /** @return array<string, mixed>|null the bill's figures and each part, for the dialog */
    protected function equalPreview(FoodOrder $order): ?array
    {
        if ($this->equal === null) {
            return null;
        }

        $parts = max(2, min(FoodEqualSplits::MAX_PARTS, (int) $this->equal['parts']));

        return FoodEqualSplits::preview($order, $parts, (float) ($this->equal['discount'] ?: 0), (float) ($this->equal['tip'] ?: 0), $this->equal['methods']);
    }
}
