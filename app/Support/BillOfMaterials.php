<?php

namespace App\Support;

use App\Enums\RecipeOwner;
use App\Models\RecipeLine;

/**
 * A factory's bills of materials taken together:
 * what each product takes, and so which are parts made here themselves, how
 * many levels deep they go, and whether one ends up being made from itself.
 */
final class BillOfMaterials
{
    /** The most levels a product can go down: an almirah of doors of panels is 3. */
    public const MAX_LEVELS = 10;

    /** @param  array<int, array<int, int|float>>  $takes  product id => what one takes, by product id */
    public function __construct(private array $takes) {}

    public static function of(int $shopId): self
    {
        $takes = [];

        foreach (RecipeLine::withoutGlobalScopes()->where('shop_id', $shopId)->where('recipeable_type', RecipeOwner::Product->value)->orderBy('id')->toBase()->get(['recipeable_id', 'product_id', 'quantity']) as $line) {
            $takes[(int) $line->recipeable_id][(int) $line->product_id] = Quantity::add($takes[(int) $line->recipeable_id][(int) $line->product_id] ?? 0, $line->quantity);
        }

        return new self($takes);
    }

    /** The same, with one product taking something else (a bill being saved, or the one an order was planned with). */
    public function with(int $productId, array $perUnit): self
    {
        return new self([$productId => $perUnit] + $this->takes);
    }

    /** @return array<int, int|float> what one of it takes; empty for something bought */
    public function perUnit(int $productId): array
    {
        return $this->takes[$productId] ?? [];
    }

    public function isMade(int $productId): bool
    {
        return $this->perUnit($productId) !== [];
    }

    /**
     * Everything under a product with its level, a product used at several
     * levels at its deepest, so whatever needs it always comes before it.
     * Null when it goes round in a circle.
     *
     * @return array<int, int>|null product id => level, 0 for the product itself, in order
     */
    public function levels(int $productId): ?array
    {
        $needsFirst = [$productId => 0];
        $queue = [$productId];

        while ($queue !== []) {
            foreach (array_keys($this->perUnit(array_shift($queue))) as $part) {
                if (! isset($needsFirst[$part])) {
                    $needsFirst[$part] = 0;
                    $queue[] = $part;
                }

                $needsFirst[$part]++;
            }
        }

        if ($needsFirst[$productId] > 0) {
            return null;
        }

        $levels = [$productId => 0];
        $queue = [$productId];
        $done = [];

        while ($queue !== []) {
            $id = array_shift($queue);
            $done[$id] = $levels[$id];

            foreach (array_keys($this->perUnit($id)) as $part) {
                $levels[$part] = max($levels[$part] ?? 0, $levels[$id] + 1);

                if (--$needsFirst[$part] === 0) {
                    $queue[] = $part;
                }
            }
        }

        if (count($done) !== count($needsFirst)) {
            return null;
        }

        asort($done);

        return $done;
    }

    /** Whether $productId is needed, at any level, to make $from. Safe where bills already go round in a circle. */
    public function reaches(int $from, int $productId): bool
    {
        $seen = [$from => true];
        $queue = [$from];

        while ($queue !== []) {
            foreach (array_keys($this->perUnit(array_shift($queue))) as $part) {
                if ($part === $productId) {
                    return true;
                }

                if (! isset($seen[$part])) {
                    $seen[$part] = true;
                    $queue[] = $part;
                }
            }
        }

        return false;
    }

    /** The most levels of any product $productId is part of, itself included. */
    public function deepestThrough(int $productId): int
    {
        $deepest = max($this->levels($productId) ?? [0]);

        foreach (array_keys($this->takes) as $made) {
            if ($made !== $productId && $this->reaches($made, $productId)) {
                $deepest = max($deepest, max($this->levels($made) ?? [0]));
            }
        }

        return $deepest;
    }
}
