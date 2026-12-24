<?php

namespace App\Actions;

use App\Enums\BusinessCategory;
use App\Enums\MealPlanCycle;
use App\Enums\MealPlanPricing;
use App\Enums\MealPlanStatus;
use App\Models\Customer;
use App\Models\MealPlan;
use App\Models\MealPlanItem;
use App\Models\MealPlanSkip;
use App\Models\MenuItem;
use App\Models\Product;
use App\Models\Shop;
use App\Support\BatchExpiry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tiffin plans (home kitchens) and standing orders (bakeries): one mechanism
 * with two names. A plan delivers the same lines to one customer on its
 * weekdays, a line may be for one weekday only, and a day the customer
 * doesn't want is a skip. Billing is MealPlanBilling's.
 */
class MealPlans
{
    public const MAX_LINES = 30;

    public const MAX_SKIP_DAYS = 62;

    /** What the shop calls them. */
    public static function title(?Shop $shop): string
    {
        return $shop?->business_category === BusinessCategory::Bakery ? 'Standing Orders' : 'Tiffin Plans';
    }

    /**
     * @param  array{customer_id?: mixed, name?: ?string, weekdays?: array, cycle?: ?string, pricing?: ?string, cycle_price?: mixed,
     *     starts_on?: ?string, ends_on?: ?string, delivery_address?: ?string, delivery_time?: ?string, note?: ?string}  $data
     * @param  list<array{source?: ?string, name?: ?string, weekday?: mixed, quantity?: mixed, unit_price?: mixed}>  $lines
     *     source is "p:<product id>", "m:<menu item id>" or empty for a line in the shop's own words
     */
    public static function save(Shop $shop, ?MealPlan $plan, array $data, array $lines, ?int $userId): MealPlan
    {
        if ($plan !== null && ! $plan->isActive()) {
            throw ValidationException::withMessages(['name' => 'This plan has ended, so it can\'t be changed.']);
        }

        $text = fn (string $key, int $max) => filled($data[$key] ?? null) ? mb_substr(trim((string) $data[$key]), 0, $max) : null;
        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) ($data['customer_id'] ?? 0));
        $weekdays = array_values(array_unique(array_filter(array_map('intval', (array) ($data['weekdays'] ?? [])), fn (int $d) => $d >= 1 && $d <= 7)));
        sort($weekdays);
        $cycle = MealPlanCycle::tryFrom((string) ($data['cycle'] ?? ''));
        $pricing = MealPlanPricing::tryFrom((string) ($data['pricing'] ?? ''));
        $price = $data['cycle_price'] ?? null;
        $starts = (string) ($data['starts_on'] ?? '');
        $ends = (string) ($data['ends_on'] ?? '');
        $isDate = fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

        $errors = array_filter([
            'customer_id' => $customer === null ? 'Choose the customer it is billed to.' : null,
            'name' => $text('name', 120) === null ? 'Give it a name, like "Lunch tiffin".' : null,
            'weekdays' => $weekdays === [] ? 'Tick the days it delivers.' : null,
            'cycle' => $cycle === null ? 'Choose how often it is billed.' : null,
            'pricing' => $pricing === null ? 'Choose how it is priced.' : null,
            'cycle_price' => $pricing === MealPlanPricing::Fixed && (! is_numeric($price) || (float) $price <= 0 || (float) $price > 10000000)
                ? 'Enter the price for each period.' : null,
            'starts_on' => ! $isDate($starts) ? 'Choose the first day.'
                : ($plan === null && $starts < CarbonImmutable::parse(BatchExpiry::today())->subDays(31)->toDateString() ? 'A new plan can start at most a month back.' : null),
            'ends_on' => $ends !== '' && (! $isDate($ends) || $ends < $starts) ? 'The last day can\'t be before the first.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $items = self::lines($shop, $lines, $weekdays, $pricing);

        return DB::transaction(function () use ($shop, $plan, $customer, $text, $weekdays, $cycle, $pricing, $price, $starts, $ends, $items, $userId) {
            $attributes = [
                'customer_id' => $customer->id, 'name' => $text('name', 120), 'weekdays' => $weekdays, 'cycle' => $cycle, 'pricing' => $pricing,
                'cycle_price' => $pricing === MealPlanPricing::Fixed ? round((float) $price, 2) : null,
                'starts_on' => $starts, 'ends_on' => $ends !== '' ? $ends : null,
                'delivery_address' => $text('delivery_address', 255), 'delivery_time' => $text('delivery_time', 60), 'note' => $text('note', 255),
            ];

            if ($plan === null) {
                $plan = MealPlan::create($attributes + ['shop_id' => $shop->id, 'user_id' => $userId]);
            } else {
                $plan->update($attributes);
                MealPlanItem::withoutGlobalScopes()->where('meal_plan_id', $plan->id)->delete();
            }

            foreach ($items as $item) {
                MealPlanItem::create($item + ['shop_id' => $shop->id, 'meal_plan_id' => $plan->id]);
            }

            return $plan->fresh(['items']);
        });
    }

    /** Ends it for good: nothing is delivered or billed after today. Periods already over are still billed. */
    public static function end(MealPlan $plan): void
    {
        if (! $plan->isActive()) {
            return;
        }

        $today = BatchExpiry::today();
        $ends = $plan->ends_on !== null && $plan->ends_on->toDateString() < $today ? $plan->ends_on->toDateString() : $today;
        $plan->update(['status' => MealPlanStatus::Ended, 'ends_on' => max($ends, $plan->starts_on->toDateString())]);
    }

    /**
     * Days off, from $from to $to (one day when $to is empty). Days already
     * billed can't change: their bill stands.
     *
     * @return int days skipped (only its delivery days count)
     */
    public static function skip(MealPlan $plan, string $from, ?string $to, ?string $reason, ?int $userId): int
    {
        [$start, $end] = self::range($plan, $from, $to);
        $reason = filled($reason) ? mb_substr(trim($reason), 0, 120) : null;
        $count = 0;

        DB::transaction(function () use ($plan, $start, $end, $reason, $userId, &$count) {
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                if (! $plan->runsOn($day)) {
                    continue;
                }

                $made = MealPlanSkip::withoutGlobalScopes()->firstOrCreate(
                    ['meal_plan_id' => $plan->id, 'skip_on' => $day->toDateString()],
                    ['shop_id' => $plan->shop_id, 'reason' => $reason, 'user_id' => $userId],
                );
                $count += $made->wasRecentlyCreated ? 1 : 0;
            }
        });

        return $count;
    }

    /** Delivers on those days after all. */
    public static function unskip(MealPlan $plan, string $from, ?string $to = null): int
    {
        [$start, $end] = self::range($plan, $from, $to);

        return MealPlanSkip::withoutGlobalScopes()->where('meal_plan_id', $plan->id)
            ->whereBetween('skip_on', [$start->toDateString(), $end->toDateString()])->delete();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    protected static function range(MealPlan $plan, string $from, ?string $to): array
    {
        $isDate = fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        $to = filled($to) ? (string) $to : $from;

        if (! $isDate($from) || ! $isDate($to) || $to < $from) {
            throw ValidationException::withMessages(['skipFrom' => 'Choose the days.']);
        }

        if (! $plan->isActive()) {
            throw ValidationException::withMessages(['skipFrom' => 'This plan has ended.']);
        }

        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);

        if ($start->diffInDays($end) >= self::MAX_SKIP_DAYS) {
            throw ValidationException::withMessages(['skipFrom' => 'At most '.self::MAX_SKIP_DAYS.' days at a time. A longer break: end the plan, or skip again later.']);
        }

        // A fixed price doesn't change with skips, so only a plan billed for what it delivers keeps its billed days.
        $billed = $plan->pricing === MealPlanPricing::PerDelivery ? MealPlanBilling::lastBilledDay($plan) : null;

        if ($billed !== null && $from <= $billed) {
            throw ValidationException::withMessages(['skipFrom' => 'Days up to '.CarbonImmutable::parse($billed)->format('d M Y').' are on a bill already. Choose later days.']);
        }

        return [$start, $end];
    }

    /** @return list<array<string, mixed>> */
    protected static function lines(Shop $shop, array $lines, array $weekdays, MealPlanPricing $pricing): array
    {
        $lines = array_values(array_filter($lines, fn ($line) => filled($line['source'] ?? null) || filled($line['name'] ?? null)));

        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Add what it delivers.']);
        }

        if (count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'At most '.self::MAX_LINES.' lines.']);
        }

        $items = [];

        foreach ($lines as $i => $line) {
            $source = (string) ($line['source'] ?? '');
            $product = str_starts_with($source, 'p:') ? Product::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) substr($source, 2)) : null;
            $menu = str_starts_with($source, 'm:') ? MenuItem::withoutGlobalScopes()->where('shop_id', $shop->id)->find((int) substr($source, 2)) : null;

            if ($source !== '' && $product === null && $menu === null) {
                throw ValidationException::withMessages(["lines.{$i}.source" => 'Choose one of your items.']);
            }

            $name = filled($line['name'] ?? null) ? mb_substr(trim((string) $line['name']), 0, 160) : ($product?->name ?? $menu?->name);
            $quantity = $line['quantity'] ?? '';
            // A fixed plan bills one amount for the period: what each line costs is only for reference.
            $price = filled($line['unit_price'] ?? null) ? $line['unit_price'] : ($product?->price ?? $menu?->price ?? ($pricing === MealPlanPricing::Fixed ? 0 : null));
            $weekday = blank($line['weekday'] ?? null) ? null : (int) $line['weekday'];

            if ($name === null) {
                throw ValidationException::withMessages(["lines.{$i}.name" => 'Say what it is.']);
            }

            if ($product !== null) {
                $product->unit->assertQuantity($quantity, "lines.{$i}.quantity", $product->name);
            } elseif (! ctype_digit((string) $quantity) || (int) $quantity < 1 || (int) $quantity > 999) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'A whole number from 1 to 999.']);
            }

            if (! is_numeric($price) || (float) $price < 0 || (float) $price > 1000000) {
                throw ValidationException::withMessages(["lines.{$i}.unit_price" => 'Enter its price.']);
            }

            if ($weekday !== null && ! in_array($weekday, $weekdays, true)) {
                throw ValidationException::withMessages(["lines.{$i}.weekday" => 'It doesn\'t deliver on '.MealPlan::dayName($weekday).'.']);
            }

            $items[] = [
                'weekday' => $weekday, 'product_id' => $product?->id, 'menu_item_id' => $menu?->id, 'name' => $name,
                'quantity' => $quantity, 'unit_price' => round((float) $price, 2),
            ];
        }

        if ($pricing === MealPlanPricing::PerDelivery && array_sum(array_column($items, 'unit_price')) <= 0) {
            throw ValidationException::withMessages(['lines' => 'Billed for what is delivered, so at least one line needs a price.']);
        }

        return $items;
    }
}
