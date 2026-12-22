<?php

namespace App\Actions;

use App\Enums\CompanyTool;
use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceKind;
use App\Enums\StockMovementKind;
use App\Models\Expense;
use App\Models\FoodIngredientUse;
use App\Models\MaintenanceJob;
use App\Models\MaintenancePart;
use App\Models\MaintenancePlan;
use App\Models\Product;
use App\Models\Shop;
use App\Models\WorkCentre;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\Quantity;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Maintenance jobs: planned work from a schedule or a breakdown, the days the
 * machine was down (which take it off the capacity board), and the spare
 * parts used. A part leaves stock like a material issued to a work order and
 * posts as a Repairs & Maintenance expense at its cost; no cash moves, as it
 * was paid for when bought.
 */
final class MaintenanceJobs
{
    /**
     * @param  array{workCentreId?: mixed, planId?: mixed, kind?: mixed, problem?: mixed, reportedOn?: mixed, downFrom?: mixed, downTo?: mixed}  $fields
     */
    public static function open(int $shopId, array $fields, ?int $userId): MaintenanceJob
    {
        $plan = filled($fields['planId'] ?? null) ? MaintenancePlan::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $fields['planId']) : null;
        $centre = WorkCentre::withoutGlobalScopes()->where('shop_id', $shopId)->whereNull('archived_at')->find($plan?->work_centre_id ?? (int) ($fields['workCentreId'] ?? 0))
            ?? throw ValidationException::withMessages(['workCentreId' => 'Choose the machine.']);
        $kind = $plan !== null ? MaintenanceKind::Planned : (MaintenanceKind::tryFrom((string) ($fields['kind'] ?? '')) ?? MaintenanceKind::Breakdown);
        $reportedOn = self::date($fields['reportedOn'] ?? null, 'reportedOn', 'Enter the day, today or earlier.', true);
        [$downFrom, $downTo] = self::downDays($fields, $reportedOn);

        if ($kind === MaintenanceKind::Breakdown && blank($fields['problem'] ?? null)) {
            throw ValidationException::withMessages(['problem' => 'Say what went wrong.']);
        }

        return DB::transaction(fn () => MaintenanceJob::create([
            'shop_id' => $shopId, 'work_centre_id' => $centre->id, 'maintenance_plan_id' => $plan?->id, 'kind' => $kind, 'status' => MaintenanceJobStatus::Open,
            'number' => (int) MaintenanceJob::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1,
            'problem' => self::text($fields['problem'] ?? ($plan?->name), 500), 'reported_on' => $reportedOn, 'down_from' => $downFrom, 'down_to' => $downTo, 'user_id' => $userId,
        ]));
    }

    /** Changes what went wrong and the days it was down, while it is open. */
    public static function update(MaintenanceJob $job, array $fields): void
    {
        self::assertOpen($job);
        [$downFrom, $downTo] = self::downDays($fields, $job->reported_on->toDateString());
        $job->update(['problem' => self::text($fields['problem'] ?? null, 500), 'down_from' => $downFrom, 'down_to' => $downTo]);
    }

    /** A spare part out of stock, at cost, as a Repairs & Maintenance expense. */
    public static function usePart(MaintenanceJob $job, int $productId, mixed $quantity, string $usedOn, ?int $userId): MaintenancePart
    {
        return DB::transaction(function () use ($job, $productId, $quantity, $usedOn, $userId) {
            $job = self::lockOpen($job);
            $product = Product::withoutGlobalScopes()->where('shop_id', $job->shop_id)->whereNull('archived_at')->find($productId)
                ?? throw ValidationException::withMessages(['partId' => 'Choose the part.']);
            $product->unit->assertQuantity($quantity, 'partQuantity', $product->name);

            if (Quantity::compare($quantity, 0) <= 0) {
                throw ValidationException::withMessages(['partQuantity' => 'Enter how many were used.']);
            }

            self::date($usedOn, 'usedOn', 'Enter the day it was used, today or earlier.', true);
            $branchId = BranchContext::current()->recordingBranchIdFor((int) $job->shop_id);
            ProductionRuns::assertMaterialsInStock((int) $job->shop_id, [$product->id => Quantity::normalize($quantity)], 'partQuantity', BranchStock::pool((int) $job->shop_id, $branchId));

            $part = MaintenancePart::create([
                'shop_id' => $job->shop_id, 'maintenance_job_id' => $job->id, 'branch_id' => $branchId, 'product_id' => $product->id,
                'quantity' => Quantity::normalize($quantity), 'used_on' => $usedOn, 'user_id' => $userId,
            ]);
            $cost = Recipes::take($product->id, Quantity::normalize($quantity), (int) $job->shop_id, $usedOn, ['maintenance_part_id' => $part->id], StockMovementKind::MaintenanceUse);

            $expense = new Expense([
                'user_id' => $userId, 'maintenance_job_id' => $job->id, 'amount' => $cost, 'expense_date' => $usedOn,
                'description' => 'Repairs & maintenance: '.$product->unit->amount($part->quantity).' '.$product->name.' on '.$job->workCentre->code.' ('.$job->reference().')',
            ]);
            $expense->shop_id = $job->shop_id;
            $expense->branch_id = $branchId;
            $expense->save();

            $part->update(['cost' => $cost, 'expense_id' => $expense->id]);
            self::recost($job);

            return $part;
        });
    }

    /** Puts a part back in stock and cancels its expense. */
    public static function undoPart(MaintenancePart $part, ?int $userId): void
    {
        DB::transaction(function () use ($part, $userId) {
            $job = self::lockOpen($part->job);
            self::giveBack($part, $userId, 'Part put back on '.$job->reference());
            self::recost($job);
        });
    }

    /** Finished: the day, what was done and when the machine was back; its schedule counts again from that day. */
    public static function complete(MaintenanceJob $job, mixed $doneOn, ?string $workDone, mixed $downTo, ?int $userId): void
    {
        DB::transaction(function () use ($job, $doneOn, $workDone, $downTo, $userId) {
            $job = self::lockOpen($job);
            $doneOn = self::date($doneOn, 'doneOn', 'Enter the day it was done, today or earlier.', true);

            if ($doneOn < $job->reported_on->toDateString()) {
                throw ValidationException::withMessages(['doneOn' => 'That is before it was reported.']);
            }

            [, $downTo] = self::downDays(['downFrom' => $job->down_from?->toDateString(), 'downTo' => blank($downTo) && $job->down_from ? $doneOn : $downTo], $job->reported_on->toDateString());
            $job->update(['status' => MaintenanceJobStatus::Done, 'done_on' => $doneOn, 'down_to' => $downTo, 'work_done' => self::text($workDone, 1000), 'done_by' => $userId]);

            if ($job->plan !== null) {
                MaintenancePlans::done($job->plan, $doneOn);
            }
        });
    }

    /** Cancelled: every part back in stock, its expenses cancelled, and no downtime. */
    public static function cancel(MaintenanceJob $job, ?string $reason, ?int $userId): void
    {
        DB::transaction(function () use ($job, $reason, $userId) {
            $job = self::lockOpen($job);

            foreach ($job->parts as $part) {
                self::giveBack($part, $userId, 'Job '.$job->reference().' cancelled');
            }

            $job->update(['status' => MaintenanceJobStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => self::text($reason, 255), 'parts_cost' => 0]);
        });
    }

    /**
     * The days each machine was down, for the capacity calendar.
     *
     * @return array<int, array<string, string>> work centre id => date => why
     */
    public static function downtime(Shop $shop, string $from, string $to): array
    {
        if (! $shop->usesTool(CompanyTool::Maintenance)) {
            return [];
        }

        $today = BatchExpiry::today();
        $jobs = MaintenanceJob::withoutGlobalScopes()->where('shop_id', $shop->id)->where('status', '!=', MaintenanceJobStatus::Cancelled->value)
            ->whereNotNull('down_from')->where('down_from', '<=', $to)->get();
        $down = [];

        foreach ($jobs as $job) {
            $until = $job->downUntil($today);

            if ($until < $from) {
                continue;
            }

            foreach (CarbonPeriod::create(max($from, $job->down_from->toDateString()), min($to, $until)) as $day) {
                $down[$job->work_centre_id][$day->toDateString()] = 'Down: '.$job->reference();
            }
        }

        return $down;
    }

    private static function giveBack(MaintenancePart $part, ?int $userId, string $reason): void
    {
        Recipes::giveBack(FoodIngredientUse::withoutGlobalScopes()->where('maintenance_part_id', $part->id)->get(), StockMovementKind::MaintenanceReturned);
        $expense = $part->expense_id !== null ? Expense::withoutGlobalScopes()->find($part->expense_id) : null;

        if ($expense !== null && ! $expense->isCancelled()) {
            CancelExpense::handle($expense, $userId, $reason, fromOwner: true);
        }

        $part->delete();
    }

    private static function recost(MaintenanceJob $job): void
    {
        $job->update(['parts_cost' => round((float) MaintenancePart::withoutGlobalScopes()->where('maintenance_job_id', $job->id)->sum('cost'), 2)]);
    }

    private static function lockOpen(MaintenanceJob $job): MaintenanceJob
    {
        $job = MaintenanceJob::withoutGlobalScopes()->whereKey($job->id)->lockForUpdate()->firstOrFail();
        self::assertOpen($job);

        return $job;
    }

    private static function assertOpen(MaintenanceJob $job): void
    {
        if (! $job->isOpen()) {
            throw ValidationException::withMessages(['job' => $job->reference().' is '.strtolower($job->status->label()).'.']);
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function downDays(array $fields, string $reportedOn): array
    {
        $from = blank($fields['downFrom'] ?? null) ? null : self::date($fields['downFrom'], 'downFrom', 'Enter the first day it was down.', false);
        $to = blank($fields['downTo'] ?? null) ? null : self::date($fields['downTo'], 'downTo', 'Enter the day it was back.', false);

        if ($to !== null && $from === null) {
            throw ValidationException::withMessages(['downFrom' => 'Enter the first day it was down.']);
        }

        if ($from !== null && $to !== null && $to < $from) {
            throw ValidationException::withMessages(['downTo' => 'It can\'t be back before it went down.']);
        }

        return [$from, $to];
    }

    private static function date(mixed $value, string $key, string $message, bool $pastOnly): string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ($pastOnly && $value > BatchExpiry::today())) {
            throw ValidationException::withMessages([$key => $message]);
        }

        return $value;
    }

    private static function text(mixed $value, int $max): ?string
    {
        return filled($value) ? mb_substr(trim((string) $value), 0, $max) : null;
    }
}
