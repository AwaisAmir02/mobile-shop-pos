<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\MaintenanceJobStatus;
use App\Enums\RecordStatus;
use App\Mail\MaintenanceDueMail;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePlan;
use App\Models\ProductionRun;
use App\Models\RoutingStep;
use App\Models\Shop;
use App\Models\WorkCentre;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use App\Support\ShopOwnerEmail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Preventive schedules: a task on a machine every so many days, or every so
 * many units made through it (production runs of the products whose routing
 * uses it), whichever comes first. Nothing is booked by itself.
 */
final class MaintenancePlans
{
    /** Days ahead, or the last tenth of its units, counted as due soon. */
    public const SOON_DAYS = 7;

    /**
     * @param  array{workCentreId?: mixed, name?: mixed, everyDays?: mixed, everyUnits?: mixed, lastDoneOn?: mixed, note?: mixed}  $fields
     */
    public static function save(int $shopId, ?MaintenancePlan $plan, array $fields): MaintenancePlan
    {
        $centre = WorkCentre::withoutGlobalScopes()->where('shop_id', $shopId)->whereNull('archived_at')->find((int) ($fields['workCentreId'] ?? 0))
            ?? throw ValidationException::withMessages(['workCentreId' => 'Choose the machine.']);
        $name = mb_substr(trim((string) ($fields['name'] ?? '')), 0, 100);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Say what is done, like Oil change.']);
        }

        $days = self::whole($fields['everyDays'] ?? null, 'everyDays', 3650);
        $units = blank($fields['everyUnits'] ?? null) ? null : $fields['everyUnits'];

        if ($units !== null && (! is_numeric($units) || (float) $units <= 0)) {
            throw ValidationException::withMessages(['everyUnits' => 'Enter how many units, more than 0.']);
        }

        if ($days === null && $units === null) {
            throw ValidationException::withMessages(['everyDays' => 'Give the days between, the units made between, or both.']);
        }

        if ($units !== null && ! RoutingStep::withoutGlobalScopes()->where('work_centre_id', $centre->id)->exists()) {
            throw ValidationException::withMessages(['everyUnits' => 'No routing goes through '.$centre->code.' yet, so units made on it can\'t be counted. Use days.']);
        }

        $lastDone = (string) ($fields['lastDoneOn'] ?? '');

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $lastDone) || $lastDone > BatchExpiry::today()) {
            throw ValidationException::withMessages(['lastDoneOn' => 'Enter the day it was last done, today or earlier.']);
        }

        $attributes = [
            'work_centre_id' => $centre->id, 'name' => $name, 'every_days' => $days, 'every_units' => $units !== null ? Quantity::normalize($units) : null,
            'note' => filled($fields['note'] ?? null) ? mb_substr(trim((string) $fields['note']), 0, 255) : null,
        ];

        if ($plan === null) {
            return MaintenancePlan::create($attributes + ['shop_id' => $shopId, 'last_done_on' => $lastDone]);
        }

        $moved = $plan->last_done_on->toDateString() !== $lastDone;
        $plan->update($attributes + ['last_done_on' => $lastDone] + ($moved ? ['reminded_at' => null] : []));

        return $plan;
    }

    public static function archive(MaintenancePlan $plan): void
    {
        $plan->update(['archived_at' => now()]);
    }

    /** Marks it done on $date (a job finished): the count starts again from there. */
    public static function done(MaintenancePlan $plan, string $date): void
    {
        if ($date >= $plan->last_done_on->toDateString()) {
            $plan->update(['last_done_on' => $date, 'reminded_at' => null]);
        }
    }

    /**
     * Each active schedule with when it is next due, most urgent first.
     *
     * @return Collection<int, array{plan: MaintenancePlan, nextOn: ?string, daysLeft: ?int, unitsSince: ?float, unitsLeft: ?float, state: string, job: ?MaintenanceJob}>
     */
    public static function due(Shop $shop): Collection
    {
        $plans = MaintenancePlan::withoutGlobalScopes()->with('workCentre')->where('shop_id', $shop->id)->whereNull('archived_at')->get();
        $open = MaintenanceJob::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', MaintenanceJobStatus::Open->value)
            ->whereIn('maintenance_plan_id', $plans->modelKeys())->get()->keyBy('maintenance_plan_id');
        $today = CarbonImmutable::parse(BatchExpiry::today());
        $rank = ['overdue' => 0, 'soon' => 1, 'ok' => 2];

        return $plans->map(function (MaintenancePlan $plan) use ($today, $open) {
            $nextOn = $plan->every_days ? $plan->last_done_on->toImmutable()->addDays($plan->every_days) : null;
            $daysLeft = $nextOn !== null ? (int) $today->diffInDays($nextOn, false) : null;
            $unitsSince = $plan->every_units ? self::unitsSince($plan) : null;
            $unitsLeft = $unitsSince !== null ? round($plan->every_units - $unitsSince, 3) : null;
            $state = match (true) {
                ($daysLeft !== null && $daysLeft <= 0) || ($unitsLeft !== null && $unitsLeft <= 0) => 'overdue',
                ($daysLeft !== null && $daysLeft <= self::SOON_DAYS) || ($unitsLeft !== null && $unitsLeft <= $plan->every_units / 10) => 'soon',
                default => 'ok',
            };

            return [
                'plan' => $plan, 'nextOn' => $nextOn?->toDateString(), 'daysLeft' => $daysLeft,
                'unitsSince' => $unitsSince, 'unitsLeft' => $unitsLeft, 'state' => $state, 'job' => $open->get($plan->id),
            ];
        })->sortBy(fn (array $row) => [$rank[$row['state']], $row['daysLeft'] ?? PHP_INT_MAX, $row['plan']->id])->values();
    }

    /** Emails each shop's owner once about schedules due now or soon, with no job open for them. Returns how many. */
    public static function remind(): int
    {
        $reminded = 0;
        $shopIds = MaintenancePlan::withoutGlobalScopes()->whereNull('archived_at')->whereNull('reminded_at')->distinct()->pluck('shop_id');

        foreach (Shop::query()->whereIn('id', $shopIds)->get() as $shop) {
            if (! $shop->usesTool(CompanyTool::Maintenance)) {
                continue;
            }

            $rows = self::due($shop)->filter(fn (array $row) => $row['state'] !== 'ok' && $row['job'] === null && $row['plan']->reminded_at === null)->values();
            $email = ShopOwnerEmail::for($shop);

            if ($rows->isEmpty()) {
                continue;
            }

            $tasks = $rows->map(fn (array $row) => [
                'machine' => $row['plan']->workCentre?->label() ?? '', 'task' => $row['plan']->name, 'now' => $row['state'] === 'overdue', 'when' => self::when($row),
            ])->all();

            try {
                if ($email !== null) {
                    Mail::to($email)->queue(new MaintenanceDueMail($shop, $tasks));
                }
            } catch (\Throwable $e) {
                // Not told, so not counted as told: tried again tomorrow.
                Log::warning('Maintenance reminder could not be queued.', ['shop' => $shop->id, 'error' => $e->getMessage()]);

                continue;
            }

            // With no email address the Due screen is the reminder.
            MaintenancePlan::withoutGlobalScopes()->whereIn('id', $rows->map(fn (array $row) => $row['plan']->id))->update(['reminded_at' => now()]);
            $reminded += $rows->count();
        }

        return $reminded;
    }

    /** "Due now", "In 3 days" or "120 units to go". */
    private static function when(array $row): string
    {
        if ($row['state'] === 'overdue') {
            return 'Due now';
        }

        if ($row['daysLeft'] !== null && $row['daysLeft'] <= self::SOON_DAYS) {
            return 'In '.$row['daysLeft'].' '.($row['daysLeft'] === 1 ? 'day' : 'days');
        }

        return rtrim(rtrim(number_format((float) $row['unitsLeft'], 3), '0'), '.').' units to go';
    }

    /** Units made through its machine since it was last done: runs of the products routed through it, rejects included. */
    public static function unitsSince(MaintenancePlan $plan): float
    {
        $products = RoutingStep::withoutGlobalScopes()->where('work_centre_id', $plan->work_centre_id)->select('product_id');

        return (float) ProductionRun::withoutGlobalScopes()->where('shop_id', $plan->shop_id)->where('status', '!=', RecordStatus::Cancelled->value)
            ->whereIn('product_id', $products)->where('made_on', '>', $plan->last_done_on->toDateString())->sum('quantity');
    }

    private static function whole(mixed $value, string $key, int $max): ?int
    {
        if (blank($value)) {
            return null;
        }

        if (! is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > $max) {
            throw ValidationException::withMessages([$key => 'Enter a whole number of days, 1 or more.']);
        }

        return (int) $value;
    }
}
