<?php

namespace App\Support;

use App\Enums\EducationTool;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A school library's rules (shops.library_settings), set by the owner:
 * how many days a book goes out for, how many a student may have at once,
 * how often a loan may be renewed, and the late fine.
 *
 * The late fine is the owner's choice: off, or a sum per day for each day a
 * book comes back late beyond the free grace days, up to an optional cap per
 * book. A fine is charged the way every school fine is: a pending FeeCharge
 * on the family's next fee voucher, so a school whose plan has no fee
 * vouchers can't switch fines on.
 */
final class LibraryRules
{
    public function __construct(
        public readonly int $loanDays,
        public readonly int $maxBooks,
        public readonly int $maxRenewals,
        public readonly bool $finesEnabled,
        public readonly int $graceDays,
        public readonly float $finePerDay,
        public readonly ?float $fineCap,
    ) {
    }

    public static function for(Shop $shop): self
    {
        $saved = is_array($shop->library_settings) ? $shop->library_settings : [];
        $cap = isset($saved['fine_cap']) && (float) $saved['fine_cap'] > 0 ? round((float) $saved['fine_cap'], 2) : null;

        return new self(
            max(1, min(180, (int) ($saved['loan_days'] ?? 14))),
            max(0, min(20, (int) ($saved['max_books'] ?? 2))),
            max(0, min(10, (int) ($saved['max_renewals'] ?? 1))),
            (bool) ($saved['fines_enabled'] ?? false),
            max(0, min(60, (int) ($saved['grace_days'] ?? 0))),
            max(0.0, round((float) ($saved['fine_per_day'] ?? 0), 2)),
            $cap,
        );
    }

    /**
     * Checks and saves what the owner set.
     *
     * @param  array{loan_days: mixed, max_books: mixed, max_renewals: mixed, fines_enabled: mixed, grace_days: mixed, fine_per_day: mixed, fine_cap: mixed}  $input
     */
    public static function save(Shop $shop, array $input): self
    {
        $data = validator($input, [
            'loan_days' => ['required', 'integer', 'min:1', 'max:180'],
            'max_books' => ['required', 'integer', 'min:0', 'max:20'],
            'max_renewals' => ['required', 'integer', 'min:0', 'max:10'],
            'fines_enabled' => ['boolean'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:60'],
            'fine_per_day' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'fine_cap' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
        ], [], [
            'loan_days' => 'loan days', 'max_books' => 'books at a time', 'max_renewals' => 'renewals',
            'grace_days' => 'grace days', 'fine_per_day' => 'fine per day', 'fine_cap' => 'most fine per book',
        ])->validate();

        $finesEnabled = (bool) ($data['fines_enabled'] ?? false);

        if ($finesEnabled && ! $shop->usesTool(EducationTool::Fees)) {
            throw ValidationException::withMessages(['fines_enabled' => 'Late fines go on fee vouchers, and your plan has no fee vouchers.']);
        }

        if ($finesEnabled && (float) ($data['fine_per_day'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['fine_per_day' => 'Enter the fine for each late day, or switch late fines off.']);
        }

        $shop->forceFill(['library_settings' => [
            'loan_days' => (int) $data['loan_days'],
            'max_books' => (int) $data['max_books'],
            'max_renewals' => (int) $data['max_renewals'],
            'fines_enabled' => $finesEnabled,
            'grace_days' => (int) $data['grace_days'],
            'fine_per_day' => round((float) ($data['fine_per_day'] ?? 0), 2),
            'fine_cap' => filled($data['fine_cap'] ?? null) && (float) $data['fine_cap'] > 0 ? round((float) $data['fine_cap'], 2) : null,
        ]])->save();

        return self::for($shop);
    }

    /** Days between the due date and the day it came back (or today), never negative. */
    public static function lateDays(string $dueOn, string $on): int
    {
        $due = CarbonImmutable::parse($dueOn)->startOfDay();
        $back = CarbonImmutable::parse($on)->startOfDay();

        return $back->greaterThan($due) ? (int) $due->diffInDays($back) : 0;
    }

    /** The fine for a book this many days late: nothing with fines off or within the grace days. */
    public function fineFor(int $lateDays): float
    {
        $charged = $lateDays - $this->graceDays;

        if (! $this->finesEnabled || $charged <= 0 || $this->finePerDay <= 0) {
            return 0.0;
        }

        $fine = round($charged * $this->finePerDay, 2);

        return $this->fineCap !== null ? min($fine, $this->fineCap) : $fine;
    }

    /** "Rs 10 a day after 2 free days, at most Rs 200 a book", or that fines are off. */
    public function fineText(): string
    {
        if (! $this->finesEnabled) {
            return 'No late fine.';
        }

        $text = 'Rs '.self::rupees($this->finePerDay).' a day late';
        $text .= $this->graceDays > 0 ? ', after '.$this->graceDays.' free '.($this->graceDays === 1 ? 'day' : 'days') : '';

        return $text.($this->fineCap !== null ? ', at most Rs '.self::rupees($this->fineCap).' a book.' : '.');
    }

    /** 10, 12.5: no trailing zeros. */
    public static function rupees(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2), '0'), '.');
    }
}
