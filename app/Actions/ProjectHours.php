<?php

namespace App\Actions;

use App\Enums\SaleLineKind;
use App\Models\Project;
use App\Models\ProjectHourBill;
use App\Models\Sale;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plain hourly billing on a project, beside its
 * milestones: with an hourly rate set, the hours logged on the project and
 * not on a milestone (those are in the milestone's price) can be billed,
 * always by someone choosing them, as one invoice for the hours ticked.
 * Hours can also be let go (not charged). Cancelling the invoice opens its
 * hours again.
 */
class ProjectHours
{
    /** Sets, or with a blank clears, what an hour bills. Hours already billed keep their rate. */
    public static function setRate(Project $project, mixed $rate): void
    {
        $project->update(['hourly_rate' => self::rate($rate)]);
    }

    public static function rate(mixed $rate): ?float
    {
        if (blank($rate)) {
            return null;
        }

        if (! is_numeric($rate) || round((float) $rate, 2) <= 0 || (float) $rate > 99999999) {
            throw ValidationException::withMessages(['hourlyRate' => 'Enter what an hour bills, or leave it blank.']);
        }

        return round((float) $rate, 2);
    }

    /** The hours that can be billed, or with $chargeable false, the ones let go. */
    public static function open(Project $project, bool $chargeable = true): Builder
    {
        return Timesheet::withoutGlobalScopes()->where('project_id', $project->id)->whereNull('project_milestone_id')->whereNull('project_hour_bill_id')->where('is_chargeable', $chargeable);
    }

    /**
     * Bills the entries chosen as one unpaid invoice; a foreign project's is
     * booked in rupees at $exchangeRate with no sales tax, like a milestone.
     *
     * @param  list<mixed>  $entryIds
     */
    public static function bill(Project $project, array $entryIds, ?int $userId, mixed $exchangeRate = null): Sale
    {
        return DB::transaction(function () use ($project, $entryIds, $userId, $exchangeRate) {
            $project = Project::withoutGlobalScopes()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            if (! $project->isActive()) {
                throw ValidationException::withMessages(['entries' => 'This project is '.mb_strtolower($project->status->label()).'.']);
            }

            if ($project->hourly_rate === null) {
                throw ValidationException::withMessages(['entries' => 'Set the project\'s hourly rate first.']);
            }

            $entries = self::chosen($project, $entryIds, true);
            $hours = round((float) $entries->sum('hours'), 2);
            $amount = round($hours * (float) $project->hourly_rate, 2);
            $rate = $project->currency !== null ? ForeignMoney::rate(blank($exchangeRate) ? $project->exchange_rate : $exchangeRate) : null;
            $from = $entries->min('worked_on')->format('d M Y');
            $to = $entries->max('worked_on')->format('d M Y');

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0.0,
                customerId: $project->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: 0.0,
                shopId: $project->shop_id,
                services: [[
                    'kind' => SaleLineKind::Custom->value,
                    'name' => $project->name.': '.Timesheets::format($hours).' hours at '.$project->money($project->hourly_rate).' ('.($from === $to ? $from : $from.' to '.$to).')',
                    'unit_price' => $rate !== null ? ForeignMoney::toRupees($amount, $rate) : $amount,
                    'quantity' => 1,
                ]],
                salesTax: $rate === null,
            );

            if ($rate !== null) {
                ForeignPayments::bookBill($sale, $project->currency, $rate, $amount);
            }

            $bill = ProjectHourBill::create(['shop_id' => $project->shop_id, 'project_id' => $project->id, 'sale_id' => $sale->id, 'hours' => $hours, 'rate' => $project->hourly_rate, 'amount' => $amount]);
            Timesheet::withoutGlobalScopes()->whereIn('id', $entries->modelKeys())->update(['project_hour_bill_id' => $bill->id]);

            return $sale;
        });
    }

    /**
     * Lets hours go, so they are never billed, or puts them back.
     *
     * @param  list<mixed>  $entryIds
     */
    public static function setChargeable(Project $project, array $entryIds, bool $chargeable): void
    {
        DB::transaction(fn () => Timesheet::withoutGlobalScopes()->whereIn('id', self::chosen($project, $entryIds, ! $chargeable)->modelKeys())->update(['is_chargeable' => $chargeable]));
    }

    /** Its invoice was cancelled: those hours can be billed again. */
    public static function billCancelled(Sale $sale): void
    {
        ProjectHourBill::withoutGlobalScopes()->where('sale_id', $sale->id)->delete();
    }

    /** @return Collection<int, Timesheet> */
    protected static function chosen(Project $project, array $entryIds, bool $chargeable): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $entryIds)));

        if ($ids === []) {
            throw ValidationException::withMessages(['entries' => 'Tick the hours first.']);
        }

        $entries = self::open($project, $chargeable)->whereIn('id', $ids)->lockForUpdate()->get();

        if ($entries->count() !== count($ids)) {
            throw ValidationException::withMessages(['entries' => 'Some of these hours were billed or removed meanwhile. Close this and open it again.']);
        }

        return $entries;
    }
}
