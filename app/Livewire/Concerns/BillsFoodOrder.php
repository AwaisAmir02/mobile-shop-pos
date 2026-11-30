<?php

namespace App\Livewire\Concerns;

use App\Actions\FoodOrders;
use App\Enums\FoodItemStatus;
use App\Models\FoodOrder;
use App\Models\Sale;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The bill dialog on a food order (food-orders.show), kept out of the order
 * screen so it stays small. One share by default; Split adds shares, and
 * each line's quantity is shared out between them (by the piece). Each
 * share has its own discount, tip and way of paying, so its own tax rate;
 * every figure shown is FoodOrders::preview, the calculation the bill is
 * made with.
 *
 * Guards: billing needs the food-orders screen (the route); nothing here
 * needs more.
 */
trait BillsFoodOrder
{
    /** @var list<array{quantities: array<int|string, string>, discount: string, tip: string, method: string, account: string}> */
    public array $shares = [];

    /** @var list<int> sale ids made by the last Bill, for their receipts */
    public array $billedSaleIds = [];

    public function openBill(): void
    {
        $order = $this->order();
        $this->shares = [$this->blankShare($order, true)];
        $this->billedSaleIds = [];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bill-order');
    }

    public function addShare(): void
    {
        if (count($this->shares) < 10) {
            $this->shares[] = $this->blankShare($this->order(), false);
        }
    }

    public function removeShare(int $index): void
    {
        if ($index === 0 || ! isset($this->shares[$index])) {
            return;
        }

        foreach ($this->shares[$index]['quantities'] as $id => $quantity) {
            $this->shares[0]['quantities'][$id] = (string) Quantity::plain(Quantity::add($this->shares[0]['quantities'][$id] ?? 0, $quantity === '' ? 0 : $quantity));
        }

        unset($this->shares[$index]);
        $this->shares = array_values($this->shares);
    }

    /** Moves one of a line from one share to the next, the tap-to-split control. */
    public function moveOne(int $lineId, int $from, int $to): void
    {
        if (! isset($this->shares[$from], $this->shares[$to])) {
            return;
        }

        $have = (float) ($this->shares[$from]['quantities'][$lineId] ?? 0);
        $step = min(1.0, $have);

        if ($step <= 0) {
            return;
        }

        $this->shares[$from]['quantities'][$lineId] = (string) Quantity::plain(Quantity::subtract($have, $step));
        $this->shares[$to]['quantities'][$lineId] = (string) Quantity::plain(Quantity::add($this->shares[$to]['quantities'][$lineId] ?? 0, $step));
    }

    public function bill(): void
    {
        try {
            $sales = FoodOrders::bill($this->order(), array_map(fn (array $share) => [
                'quantities' => $share['quantities'],
                'discount' => $share['discount'],
                'tip' => $share['tip'],
                'payment_method' => $share['method'] === 'unpaid' ? null : ($share['method'] === 'cash' ? 'cash' : 'account'),
                'shop_account_id' => is_numeric($share['method']) ? (int) $share['method'] : null,
            ], $this->shares), Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->billedSaleIds = array_map(fn (Sale $sale) => $sale->id, $sales);
        $this->toastSuccess(count($sales) === 1 ? 'Billed.' : count($sales).' bills made, one per share.');
    }

    /** @return list<array<string, mixed>> each share's figures, for the dialog */
    protected function sharePreviews(FoodOrder $order): array
    {
        return array_map(fn (array $share, int $i) => FoodOrders::preview(
            $order,
            $share['quantities'],
            (float) ($share['discount'] === '' ? 0 : $share['discount']),
            (float) ($share['tip'] === '' ? 0 : $share['tip']),
            $share['method'] === 'unpaid' ? null : ($share['method'] === 'cash' ? 'cash' : 'account'),
            is_numeric($share['method']) ? (int) $share['method'] : null,
            $i === 0 && $order->order_type === \App\Enums\FoodOrderType::Delivery,
            $i === 0,
        ), $this->shares, array_keys($this->shares));
    }

    /** @return array{quantities: array<int, string>, discount: string, tip: string, method: string, account: string} */
    protected function blankShare(FoodOrder $order, bool $everything): array
    {
        $quantities = [];

        foreach ($order->items()->whereNull('sale_id')->where('status', '!=', FoodItemStatus::Void->value)->get() as $line) {
            $quantities[$line->id] = $everything ? (string) Quantity::plain($line->quantity) : '0';
        }

        // Delivery is usually paid to the rider; anything else at the counter.
        $method = $order->order_type === \App\Enums\FoodOrderType::Delivery ? 'unpaid' : 'cash';

        return ['quantities' => $quantities, 'discount' => '', 'tip' => '', 'method' => $method, 'account' => ''];
    }
}
