<?php

namespace App\Exceptions;

use App\Enums\LimitKey;
use App\Support\PlanRow;
use RuntimeException;

/**
 * The shop's plan doesn't allow one more: a LimitKey (products, branches...)
 * or a plan row's own limit (PlanCounters: food orders, students...).
 * Screens show the message; a row's is thrown by PlanLimitGuard when the
 * record is created, and shown by the Livewire hook in AppServiceProvider.
 */
class UsageLimitReached extends RuntimeException
{
    public function __construct(public readonly ?LimitKey $key, public readonly int $limit, public readonly ?PlanRow $row = null)
    {
        $amount = $row !== null ? (string) $row->amountLabel($limit) : number_format($limit).' '.$key->unit($limit).($key->isMonthly() ? ' a month' : '');

        parent::__construct('Your plan allows '.$amount.'. Upgrade your plan or buy an add-on in Plan & Usage to add more.');
    }

    public static function forRow(PlanRow $row, int $limit): self
    {
        return new self($row->limitKey, $limit, $row);
    }
}
