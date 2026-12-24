<?php

namespace App\Actions;

use App\Enums\FoodTool;
use App\Enums\MealPlanPricing;
use App\Enums\MealPlanStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Models\MealPlan;
use App\Models\MealPlanBill;
use App\Models\MealPlanItem;
use App\Models\MealPlanSkip;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Billing tiffin plans and standing orders (App\Actions\MealPlans), the
 * Retainers pattern: the daily meal-plans:bill run bills each period once,
 * as an unpaid bill on the customer's account, and "Bill now" does the same
 * by hand.
 *
 * Priced per delivery, a period is billed the day after it ends, for the
 * days it delivered (its weekdays inside its dates, less skips), so its
 * products leave stock then, not on each day. A fixed price is billed when
 * the period starts, in proportion for a period the plan only partly covers.
 */
class MealPlanBilling
{
    /** How far back a period can be billed: no years of bills from a mistyped start date. */
    public const MAX_PERIODS = 400;

    /**
     * Periods due on $today and not billed yet, oldest first.
     *
     * @return list<array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}>
     */
    public static function duePeriods(MealPlan $plan, ?string $today = null): array
    {
        $today ??= BatchExpiry::today();
        $billed = MealPlanBill::withoutGlobalScopes()->where('meal_plan_id', $plan->id)->pluck('period')->all();
        $ends = $plan->ends_on?->toDateString();
        $periods = [];
        $day = CarbonImmutable::parse($plan->starts_on->toDateString());

        for ($i = 0; $i < self::MAX_PERIODS; $i++) {
            [$key, $start, $end] = $plan->cycle->periodOf($day);

            if ($start->toDateString() > $today || ($ends !== null && $start->toDateString() > $ends)) {
                break;
            }

            $lastDay = $ends !== null && $ends < $end->toDateString() ? $ends : $end->toDateString();
            $due = $plan->pricing === MealPlanPricing::Fixed ? true : $lastDay < $today;

            if ($due && ! in_array($key, $billed, true)) {
                $periods[] = [$key, $start, $end];
            }

            $day = $end->addDay();
        }

        return $periods;
    }

    /**
     * The days it delivers in a period, inside its own dates, and how many of
     * them were skipped.
     *
     * @return array{days: list<CarbonImmutable>, skipped: int}
     */
    public static function deliveries(MealPlan $plan, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $skips = MealPlanSkip::withoutGlobalScopes()->where('meal_plan_id', $plan->id)
            ->whereBetween('skip_on', [$start->toDateString(), $end->toDateString()])
            ->pluck('skip_on')->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())->all();
        $days = [];
        $skipped = 0;

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            if (! $plan->runsOn($day)) {
                continue;
            }

            if (in_array($day->toDateString(), $skips, true)) {
                $skipped++;
            } else {
                $days[] = $day;
            }
        }

        return ['days' => $days, 'skipped' => $skipped];
    }

    /**
     * What a set of days comes to, line by line: each line's quantity on the
     * days it applies, added up.
     *
     * @param  list<CarbonImmutable>  $days
     * @return list<array{item: MealPlanItem, quantity: int|float, amount: float}>
     */
    public static function totals(Collection $items, array $days): array
    {
        $rows = [];

        foreach ($items as $item) {
            $times = count(array_filter($days, fn (CarbonImmutable $day) => $item->appliesOn($day->dayOfWeekIso)));

            if ($times > 0) {
                $quantity = Quantity::fromThousandths(Quantity::toThousandths($item->quantity) * $times);
                $rows[] = ['item' => $item, 'quantity' => $quantity, 'amount' => Quantity::money($item->unit_price, $quantity)];
            }
        }

        return $rows;
    }

    /** The last day billed for what was delivered: skips up to it can't change. Null when nothing is. */
    public static function lastBilledDay(MealPlan $plan): ?string
    {
        $last = MealPlanBill::withoutGlobalScopes()->where('meal_plan_id', $plan->id)->max('period_end');

        return $last !== null ? CarbonImmutable::parse($last)->toDateString() : null;
    }

    /**
     * Bills every period due across all shops (the daily meal-plans:bill
     * run). A plan that can't be billed (its stock is short, say) keeps the
     * reason on itself and the run goes on with the others.
     *
     * @return int bills made
     */
    public static function billDue(?string $today = null): int
    {
        $today ??= BatchExpiry::today();
        $made = 0;
        $shops = [];

        MealPlan::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('status', MealPlanStatus::Active->value)
                ->orWhere('ends_on', '>=', CarbonImmutable::parse($today)->subDays(40)->toDateString()))
            ->orderBy('id')
            ->each(function (MealPlan $plan) use ($today, &$made, &$shops) {
                $shops[$plan->shop_id] ??= (bool) Shop::find($plan->shop_id)?->usesTool(FoodTool::MealPlans);

                if (! $shops[$plan->shop_id]) {
                    return;
                }

                try {
                    foreach (self::duePeriods($plan, $today) as $period) {
                        $made += self::billPeriod($plan, $period, null) !== null ? 1 : 0;
                    }

                    $plan->bill_error === null ?: $plan->update(['bill_error' => null]);
                } catch (\Throwable $e) {
                    $reason = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : $e->getMessage();
                    $plan->update(['bill_error' => mb_substr((string) $reason, 0, 255)]);
                    Log::warning('Meal plan '.$plan->id.' could not be billed: '.$reason);
                }
            });

        return $made;
    }

    /** The oldest period due, billed now. Null when nothing is due, or nothing was delivered in it. */
    public static function billNow(MealPlan $plan, ?int $userId): ?Sale
    {
        $period = self::duePeriods($plan)[0] ?? null;

        if ($period === null) {
            throw ValidationException::withMessages(['plan' => 'Nothing is due on this plan yet.']);
        }

        $sale = self::billPeriod($plan, $period, $userId);
        $plan->update(['bill_error' => null]);

        return $sale;
    }

    /** A period billed again after its bill was cancelled. */
    public static function billAgain(MealPlanBill $bill, ?int $userId): ?Sale
    {
        $sale = $bill->sale_id !== null ? Sale::withoutGlobalScopes()->find($bill->sale_id) : null;

        if ($sale !== null && ! $sale->isCancelled()) {
            throw ValidationException::withMessages(['plan' => 'This period\'s bill is still standing. Cancel it first to bill it again.']);
        }

        $plan = MealPlan::withoutGlobalScopes()->findOrFail($bill->meal_plan_id);

        return self::billPeriod($plan, [$bill->period, CarbonImmutable::parse($bill->period_start), CarbonImmutable::parse($bill->period_end)], $userId, replacing: true);
    }

    /** @param  array{0: string, 1: CarbonImmutable, 2: CarbonImmutable}  $period */
    protected static function billPeriod(MealPlan $plan, array $period, ?int $userId, bool $replacing = false): ?Sale
    {
        [$key, $start, $end] = $period;

        return DB::transaction(function () use ($plan, $key, $start, $end, $userId, $replacing) {
            $plan = MealPlan::withoutGlobalScopes()->with('items')->whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $bill = MealPlanBill::withoutGlobalScopes()->where('meal_plan_id', $plan->id)->where('period', $key)->lockForUpdate()->first();

            if ($bill !== null && ! $replacing) {
                throw ValidationException::withMessages(['plan' => 'That period has already been billed.']);
            }

            $deliveries = self::deliveries($plan, $start, $end);
            $sale = self::sale($plan, $start, $end, $deliveries['days'], $userId);
            $row = ['sale_id' => $sale?->id, 'deliveries' => count($deliveries['days']), 'skipped' => $deliveries['skipped']];

            if ($bill === null) {
                MealPlanBill::create($row + [
                    'shop_id' => $plan->shop_id, 'meal_plan_id' => $plan->id, 'period' => $key,
                    'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                ]);
            } else {
                $bill->update($row);
            }

            return $sale;
        });
    }

    /** @param  list<CarbonImmutable>  $days  delivered */
    protected static function sale(MealPlan $plan, CarbonImmutable $start, CarbonImmutable $end, array $days, ?int $userId): ?Sale
    {
        $label = $plan->cycle->periodLabel($start);
        $products = [];
        $services = [];

        if ($plan->pricing === MealPlanPricing::Fixed) {
            $amount = self::fixedAmount($plan, $start, $end);

            if ($amount <= 0) {
                return null;
            }

            $services[] = self::serviceLine(null, $plan->name.' · '.$label, $amount, 1);
        } else {
            foreach (self::totals($plan->items, $days) as $row) {
                $item = $row['item'];

                if ($item->product_id !== null) {
                    $products[] = ['product_id' => $item->product_id, 'quantity' => $row['quantity'], 'discount' => 0, 'custom_price' => (float) $item->unit_price];
                } else {
                    $services[] = self::serviceLine($item->menu_item_id, $item->name.' · '.$label, (float) $item->unit_price, (int) $row['quantity']);
                }
            }

            if ($products === [] && $services === []) {
                return null;
            }
        }

        return CreateSale::handle(
            lines: $products,
            invoiceDiscount: 0.0,
            customerId: $plan->customer_id,
            userId: $userId,
            saleDate: BatchExpiry::today(),
            amountPaid: 0.0,
            shopId: $plan->shop_id,
            attributes: ['source' => SaleSource::FoodOrder],
            services: $services,
            food: ['order_type' => null, 'tip' => 0, 'tip_employee_id' => null, 'food_order_id' => null],
        );
    }

    /**
     * A fixed price for a whole period, or its share of one the plan starts
     * or ends inside: its delivery days in the plan's dates over all its
     * delivery days in the period.
     */
    public static function fixedAmount(MealPlan $plan, CarbonImmutable $start, CarbonImmutable $end): float
    {
        $all = 0;
        $covered = 0;
        $weekdays = array_map('intval', $plan->weekdays ?? []);

        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            if (in_array($day->dayOfWeekIso, $weekdays, true)) {
                $all++;
                $covered += $plan->runsOn($day) ? 1 : 0;
            }
        }

        return $all === 0 ? 0.0 : round((float) $plan->cycle_price * $covered / $all, 2);
    }

    /** @return array<string, mixed> */
    protected static function serviceLine(?int $menuItemId, string $name, float $price, int $quantity): array
    {
        return array_filter([
            'kind' => SaleLineKind::Menu->value, 'menu_item_id' => $menuItemId, 'name' => mb_substr($name, 0, 255),
            'unit_price' => (string) $price, 'quantity' => $quantity, 'discount' => '0',
        ], fn ($value) => $value !== null);
    }

    /**
     * Who gets what on a day: each plan that delivers then, its lines for
     * that weekday and whether it is skipped. Ended plans still show days
     * inside their dates.
     *
     * @return list<array{plan: MealPlan, items: Collection<int, MealPlanItem>, skipped: bool}>
     */
    public static function day(CarbonImmutable $day): array
    {
        $date = $day->toDateString();
        $plans = MealPlan::query()->with(['customer', 'items'])
            ->where('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))
            ->whereJsonContains('weekdays', $day->dayOfWeekIso)
            ->orderBy('delivery_time')->orderBy('name')->limit(1000)->get();
        $skipped = MealPlanSkip::query()->whereIn('meal_plan_id', $plans->modelKeys())->where('skip_on', $date)->pluck('meal_plan_id')->all();

        return $plans->map(fn (MealPlan $plan) => [
            'plan' => $plan,
            'items' => $plan->items->filter(fn (MealPlanItem $item) => $item->appliesOn($day->dayOfWeekIso))->values(),
            'skipped' => in_array($plan->id, $skipped, true),
        ])->all();
    }
}
