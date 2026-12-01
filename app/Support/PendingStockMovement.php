<?php

namespace App\Support;

use App\Actions\StockMovements;
use App\Enums\StockMovementKind;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;

/**
 * A stock change already applied (StockMovements::change) whose rows wait for
 * their document, such as a sale whose lines are saved after its stock is
 * taken. log() it once, in the same transaction.
 */
final class PendingStockMovement
{
    private bool $logged = false;

    public function __construct(
        public readonly Product $product,
        public readonly int|float $before,
        public readonly int|float $delta,
    ) {}

    /**
     * @param  list<array{quantity: int|float|string, stock_in_id?: ?int, cost_price?: float|string|null, line_id?: ?int}>  $slices
     */
    public function log(StockMovementKind $kind, Model $source, string $movedOn, ?int $userId, array $slices = [], ?string $note = null): void
    {
        if ($this->logged) {
            throw new \LogicException('This stock movement has already been logged.');
        }

        $this->logged = true;
        StockMovements::write($this->product, $this->before, $this->delta, $kind, $source, $movedOn, $userId, $slices, $note);
    }
}
