<?php

namespace App\Actions;

use App\Enums\CashShiftStatus;
use App\Enums\RetailTool;
use App\Models\CashShift;
use App\Models\MoneyEntry;
use App\Models\Shop;
use App\Models\User;
use App\Support\BranchContext;
use App\Support\MoneyFlow;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A cashier's shift at the counter. It belongs to the person, not to a till:
 * the register has no till, and each payment already says who took it and
 * whether it went into cash or one of the branch's cash drawers. So a shift
 * opens on one of those (its bucket) with a float, and what should be there
 * when it closes is that float plus the money the cashier recorded into or
 * out of it while the shift was open: MoneyFlow, narrowed to them and those
 * hours, so it never disagrees with Cash & Balances.
 *
 * Closing books the difference into Cash & Balances, as a count does, so cash
 * in hand matches what was counted. Reopening a shift undoes that.
 */
class CashShifts
{
    /** The shift this person has open, if any. */
    public static function openFor(User $user): ?CashShift
    {
        return CashShift::query()
            ->where('user_id', $user->id)
            ->where('status', CashShiftStatus::Open->value)
            ->latest('opened_at')
            ->first();
    }

    /**
     * What a shift can be counted against at a branch: its cash, then any
     * cash drawer kept there.
     *
     * @return array<string, string> bucket key => label
     */
    public static function buckets(int $shopId, int $branchId): array
    {
        $flow = new MoneyFlow($shopId);

        return collect($flow->buckets())
            ->filter(fn (array $bucket) => $bucket['branch_id'] === $branchId)
            ->sortBy(fn (array $bucket) => ($bucket['kind'] === 'cash' ? '0' : '1').$bucket['label'])
            ->map(fn (array $bucket) => $bucket['kind'] === 'cash' ? $bucket['label'] : $bucket['label'].' (cash drawer)')
            ->all();
    }

    public static function open(User $user, string $bucket, float $float, ?string $note = null): CashShift
    {
        $shopId = (int) $user->shop_id;
        $branchId = BranchContext::current()->recordingBranchIdFor($shopId);

        if (! array_key_exists($bucket, self::buckets($shopId, $branchId))) {
            throw ValidationException::withMessages(['bucket' => 'Choose the cash you are counting.']);
        }

        if (round($float, 2) < 0) {
            throw ValidationException::withMessages(['openingFloat' => 'The float can\'t be below zero.']);
        }

        return DB::transaction(function () use ($user, $shopId, $branchId, $bucket, $float, $note) {
            // One open shift per person: the lock makes two taps on Open give one shift.
            User::whereKey($user->id)->lockForUpdate()->first();

            if (self::openFor($user) !== null) {
                throw ValidationException::withMessages(['bucket' => 'You already have a shift open. Close it first.']);
            }

            return CashShift::create([
                'shop_id' => $shopId,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'bucket' => $bucket,
                'opening_float' => round($float, 2),
                'opened_at' => now(),
                'status' => CashShiftStatus::Open,
                'note' => filled($note) ? mb_substr(trim($note), 0, 255) : null,
            ]);
        });
    }

    /**
     * The money the cashier moved through the shift's cash, oldest first:
     * each MoneyFlow row (date, amount, source, label) up to $until (now
     * while it's open). Openings and counts are left out: nobody handed
     * those over the counter.
     */
    public static function movements(CashShift $shift, ?CarbonInterface $until = null): Collection
    {
        $until ??= $shift->closed_at ?? now();

        return (new MoneyFlow((int) $shift->shop_id))
            ->recordedBy((int) $shift->user_id, $shift->opened_at, $until)
            ->movements()
            ->filter(fn (array $row) => $row['bucket'] === $shift->bucket && $row['source'] !== 'entry')
            ->values();
    }

    /** @return array{in: float, out: float, expected: float, by_source: Collection} */
    public static function summary(CashShift $shift, ?CarbonInterface $until = null): array
    {
        $rows = self::movements($shift, $until);
        $in = round($rows->where('amount', '>', 0)->sum('amount'), 2);
        $out = round(-$rows->where('amount', '<', 0)->sum('amount'), 2);

        return [
            'in' => $in,
            'out' => $out,
            'expected' => round((float) $shift->opening_float + $in - $out, 2),
            'by_source' => $rows->groupBy('source')->map(fn (Collection $group) => [
                'in' => round($group->where('amount', '>', 0)->sum('amount'), 2),
                'out' => round(-$group->where('amount', '<', 0)->sum('amount'), 2),
            ]),
        ];
    }

    public static function close(CashShift $shift, float $counted, ?string $note, int $closedBy): CashShift
    {
        if (round($counted, 2) < 0) {
            throw ValidationException::withMessages(['countedAmount' => 'The count can\'t be below zero.']);
        }

        return DB::transaction(function () use ($shift, $counted, $note, $closedBy) {
            $shift = CashShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if (! $shift->isOpen()) {
                throw ValidationException::withMessages(['countedAmount' => 'This shift is already closed.']);
            }

            $closedAt = now();
            $expected = self::summary($shift, $closedAt)['expected'];
            $difference = round($counted - $expected, 2);
            $entry = abs($difference) >= 0.005
                ? MoneyEntries::shiftDifference(
                    (int) $shift->shop_id,
                    $shift->bucket,
                    $difference,
                    MoneyFlow::today(),
                    $closedBy,
                    'Shift '.$shift->number().' ('.$shift->user?->name.')',
                )
                : null;

            $shift->update([
                'status' => CashShiftStatus::Closed,
                'closed_at' => $closedAt,
                'closed_by' => $closedBy,
                'expected' => $expected,
                'counted' => round($counted, 2),
                'difference' => $difference,
                'money_entry_id' => $entry?->id,
                'note' => filled($note) ? mb_substr(trim($note), 0, 255) : $shift->note,
            ]);

            return $shift;
        });
    }

    /**
     * Closed by mistake, or counted wrong: open again, with its correction
     * taken out of Cash & Balances. Only while its cashier has no other shift open.
     */
    public static function reopen(CashShift $shift, int $userId, string $reason): CashShift
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reopenReason' => 'Say why it is being reopened.']);
        }

        return DB::transaction(function () use ($shift, $userId, $reason) {
            $shift = CashShift::whereKey($shift->id)->lockForUpdate()->firstOrFail();

            if ($shift->isOpen()) {
                return $shift;
            }

            $otherOpen = CashShift::query()->where('user_id', $shift->user_id)->where('status', CashShiftStatus::Open->value)->exists();

            if ($otherOpen) {
                throw ValidationException::withMessages(['reopenReason' => 'This cashier has another shift open. Close that one first.']);
            }

            if (($entry = MoneyEntry::withoutGlobalScopes()->find($shift->money_entry_id)) !== null) {
                MoneyEntries::cancel($entry, $userId, 'Shift '.$shift->number().' reopened: '.trim($reason), fromShift: true);
            }

            $shift->update([
                'status' => CashShiftStatus::Open,
                'closed_at' => null,
                'closed_by' => null,
                'expected' => null,
                'counted' => null,
                'difference' => null,
                'money_entry_id' => null,
            ]);

            return $shift;
        });
    }

    /** Whether this shop asks its cashiers to open a shift before they sell. */
    public static function required(?Shop $shop): bool
    {
        return $shop !== null && $shop->cash_shifts_required && $shop->usesTool(RetailTool::CashShifts);
    }

    /** The register refuses a sale with no open shift, where the owner asked for one. */
    public static function assertCanSell(User $user): void
    {
        if (self::required($user->shop) && self::openFor($user) === null) {
            throw ValidationException::withMessages(['shift' => 'Open your shift before making a sale: tap Open shift at the top.']);
        }
    }
}
