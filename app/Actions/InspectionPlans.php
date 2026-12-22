<?php

namespace App\Actions;

use App\Enums\CheckKind;
use App\Enums\CompanyTool;
use App\Enums\InspectionStage;
use App\Models\InspectionCheck;
use App\Models\Product;
use App\Models\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a product is inspected against, on arrival and when it is made. Only
 * products with checks for a stage are inspected at it: everything else goes
 * into stock as it always has.
 */
final class InspectionPlans
{
    public const MAX_CHECKS = 30;

    /** @return Collection<int, InspectionCheck> */
    public static function checks(Product $product, InspectionStage $stage): Collection
    {
        return InspectionCheck::withoutGlobalScopes()->where('product_id', $product->id)->where('stage', $stage->value)->orderBy('position')->orderBy('id')->get();
    }

    /**
     * @param  list<array{name?: mixed, kind?: mixed, min?: mixed, max?: mixed, unit?: mixed}>  $rows  every check, in order; none removes the plan
     */
    public static function save(Product $product, InspectionStage $stage, array $rows): void
    {
        $rows = array_values(array_filter($rows, fn (array $row) => trim((string) ($row['name'] ?? '')) !== ''));

        if (count($rows) > self::MAX_CHECKS) {
            throw ValidationException::withMessages(['checks' => 'Keep it to '.self::MAX_CHECKS.' checks.']);
        }

        $checks = [];

        foreach ($rows as $i => $row) {
            $kind = CheckKind::tryFrom((string) ($row['kind'] ?? '')) ?? throw ValidationException::withMessages(["checks.$i.kind" => 'Choose how it is checked.']);
            [$min, $max] = [self::limit($row['min'] ?? null, "checks.$i.min"), self::limit($row['max'] ?? null, "checks.$i.max")];

            if ($kind === CheckKind::Measure && $min === null && $max === null) {
                throw ValidationException::withMessages(["checks.$i.min" => 'Give the lowest or highest it may be.']);
            }

            if ($min !== null && $max !== null && $min > $max) {
                throw ValidationException::withMessages(["checks.$i.max" => 'The highest must be at least the lowest.']);
            }

            $measured = $kind === CheckKind::Measure;
            $checks[] = [
                'shop_id' => $product->shop_id, 'product_id' => $product->id, 'stage' => $stage->value, 'position' => $i,
                'name' => mb_substr(trim((string) $row['name']), 0, 100), 'kind' => $kind->value,
                'min' => $measured ? $min : null, 'max' => $measured ? $max : null,
                'unit' => $measured && filled($row['unit'] ?? null) ? mb_substr(trim((string) $row['unit']), 0, 20) : null,
            ];
        }

        DB::transaction(function () use ($product, $stage, $checks) {
            InspectionCheck::withoutGlobalScopes()->where('product_id', $product->id)->where('stage', $stage->value)->delete();

            foreach ($checks as $check) {
                InspectionCheck::create($check);
            }
        });
    }

    /**
     * Which of $productIds are inspected at $stage in this shop.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public static function inspected(Shop $shop, array $productIds, InspectionStage $stage): array
    {
        if ($productIds === [] || ! $shop->usesTool(CompanyTool::Quality)) {
            return [];
        }

        return InspectionCheck::withoutGlobalScopes()->where('shop_id', $shop->id)->where('stage', $stage->value)
            ->whereIn('product_id', $productIds)->distinct()->pluck('product_id')->map(fn ($id) => (int) $id)->all();
    }

    /** The stages this shop inspects at: when made only where it makes things. */
    public static function stages(Shop $shop): array
    {
        return $shop->usesTool(CompanyTool::Manufacturing) ? InspectionStage::cases() : [InspectionStage::Incoming];
    }

    private static function limit(mixed $value, string $key): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if (! is_numeric($value) || abs((float) $value) > 9999999999) {
            throw ValidationException::withMessages([$key => 'Enter a number.']);
        }

        return round((float) $value, 4);
    }
}
