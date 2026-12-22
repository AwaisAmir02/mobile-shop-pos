<?php

namespace App\Actions;

use App\Models\Product;
use App\Models\RoutingStep;
use App\Models\WorkCentre;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A product's routing: the steps it goes through, where, and how long each takes. Costing never reads it. */
final class Routings
{
    public const MAX_STEPS = 30;

    /** @return Collection<int, RoutingStep> in order */
    public static function steps(Product $product): Collection
    {
        return RoutingStep::withoutGlobalScopes()->with('workCentre')->where('product_id', $product->id)->orderBy('position')->orderBy('id')->get();
    }

    /** @param  list<array{name?: mixed, workCentreId?: mixed, setup?: mixed, perUnit?: mixed}>  $rows  every step in order; none removes the routing */
    public static function save(Product $product, array $rows): void
    {
        $rows = array_values(array_filter($rows, fn (array $row) => trim((string) ($row['name'] ?? '')) !== '' || filled($row['workCentreId'] ?? null)));

        if (count($rows) > self::MAX_STEPS) {
            throw ValidationException::withMessages(['steps' => 'Keep it to '.self::MAX_STEPS.' steps.']);
        }

        $centres = WorkCentre::withoutGlobalScopes()->where('shop_id', $product->shop_id)->whereNull('archived_at')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $steps = [];

        foreach ($rows as $i => $row) {
            $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 100);
            $centre = (int) ($row['workCentreId'] ?? 0);
            [$setup, $perUnit] = [$row['setup'] ?? '', $row['perUnit'] ?? ''];

            if ($name === '') {
                throw ValidationException::withMessages(["steps.$i.name" => 'Name the step, like Cutting.']);
            }

            if (! in_array($centre, $centres, true)) {
                throw ValidationException::withMessages(["steps.$i.workCentreId" => 'Choose where it is done.']);
            }

            foreach (['setup' => $setup, 'perUnit' => $perUnit] as $key => $value) {
                if (! (blank($value) || (is_numeric($value) && (float) $value >= 0 && (float) $value <= 100000))) {
                    throw ValidationException::withMessages(["steps.$i.$key" => 'Enter minutes, 0 or more.']);
                }
            }

            if ((float) $setup + (float) $perUnit <= 0) {
                throw ValidationException::withMessages(["steps.$i.perUnit" => 'Give the minutes it takes.']);
            }

            $steps[] = [
                'shop_id' => $product->shop_id, 'product_id' => $product->id, 'work_centre_id' => $centre, 'position' => $i, 'name' => $name,
                'setup_minutes' => round((float) $setup, 2), 'minutes_per_unit' => round((float) $perUnit, 3),
            ];
        }

        DB::transaction(function () use ($product, $steps) {
            RoutingStep::withoutGlobalScopes()->where('product_id', $product->id)->delete();

            foreach ($steps as $step) {
                RoutingStep::create($step);
            }
        });
    }
}
