<?php

namespace App\Actions;

use App\Enums\ProjectStatus;
use App\Enums\SaleLineKind;
use App\Models\Customer;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\Timesheet;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An agency's projects, billed by milestone (Company group P1,
 * CompanyTool::Projects).
 *
 * A project is its milestones: each is an amount billed as an invoice of
 * its own (bill), through CreateSale with one SaleLineKind::Custom line and
 * the shop's sales tax, so dues, payments, client withholding and the
 * ledger are the ordinary ones. Cancelling that invoice opens the milestone
 * again (billCancelled). Milestones not billed yet can be changed; a billed
 * one stays as it was billed.
 */
class Projects
{
    /**
     * @param  list<array{title?: mixed, amount?: mixed, due_on?: mixed}>  $milestones
     */
    public static function create(int $shopId, int $customerId, string $name, ?string $startsOn, ?string $dueOn, ?string $note, array $milestones, ?int $userId, ?string $currency = null, mixed $exchangeRate = null): Project
    {
        // Company group P2: a project billed in a foreign currency; its milestones are in it.
        $foreign = ForeignMoney::currency($currency);
        $rate = $foreign !== null ? ForeignMoney::rate($exchangeRate) : null;

        $customer = Customer::withoutGlobalScopes()->where('shop_id', $shopId)->find($customerId)
            ?? throw ValidationException::withMessages(['customerId' => 'Choose the client.']);
        $name = mb_substr(trim($name), 0, 150);

        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Give the project a name.']);
        }

        if (filled($startsOn) && filled($dueOn) && $dueOn < $startsOn) {
            throw ValidationException::withMessages(['dueOn' => 'It can\'t be due before it starts.']);
        }

        $rows = self::milestoneRows($milestones);

        return DB::transaction(function () use ($shopId, $customer, $name, $startsOn, $dueOn, $note, $rows, $userId, $foreign, $rate) {
            $number = (int) Project::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1;

            $project = Project::create([
                'shop_id' => $shopId,
                'number' => $number,
                'customer_id' => $customer->id,
                'name' => $name,
                'status' => ProjectStatus::Active,
                'starts_on' => filled($startsOn) ? $startsOn : null,
                'due_on' => filled($dueOn) ? $dueOn : null,
                'note' => filled($note) ? mb_substr(trim($note), 0, 2000) : null,
                'user_id' => $userId,
                'currency' => $foreign,
                'exchange_rate' => $rate,
            ]);

            foreach ($rows as $position => $row) {
                $project->milestones()->create($row + ['shop_id' => $shopId, 'position' => $position]);
            }

            return $project->fresh('milestones');
        });
    }

    /**
     * Replaces the milestones not billed yet; billed ones stay as they are,
     * ahead of the new ones.
     *
     * @param  list<array{title?: mixed, amount?: mixed, due_on?: mixed}>  $milestones
     */
    public static function saveMilestones(Project $project, array $milestones): void
    {
        $rows = self::milestoneRows($milestones, allowNone: true);

        DB::transaction(function () use ($project, $rows) {
            $project = self::lockActive($project);
            $project->milestones()->whereNull('sale_id')->delete();
            $after = (int) $project->milestones()->max('position') + 1;

            foreach (array_values($rows) as $i => $row) {
                $project->milestones()->create($row + ['shop_id' => $project->shop_id, 'position' => $after + $i]);
            }
        });
    }

    /**
     * Bills one milestone as an invoice of its own, unpaid; it is paid like any bill.
     * A foreign project's milestone is booked in rupees at $rate (the project's own if none),
     * with no sales tax: an export of services is zero-rated.
     */
    public static function billMilestone(ProjectMilestone $milestone, ?int $userId, mixed $rate = null): Sale
    {
        return DB::transaction(function () use ($milestone, $userId, $rate) {
            $milestone = ProjectMilestone::withoutGlobalScopes()->whereKey($milestone->id)->lockForUpdate()->firstOrFail();
            $project = self::lockActive(Project::withoutGlobalScopes()->findOrFail($milestone->project_id));

            if ($milestone->isBilled()) {
                throw ValidationException::withMessages(['milestone' => 'This milestone has already been billed.']);
            }

            $rate = $project->currency !== null ? ForeignMoney::rate(blank($rate) ? $project->exchange_rate : $rate) : null;

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: 0.0,
                customerId: $project->customer_id,
                userId: $userId,
                saleDate: BatchExpiry::today(),
                amountPaid: 0.0,
                shopId: $project->shop_id,
                services: [['kind' => SaleLineKind::Custom->value, 'name' => mb_substr($project->name.': '.$milestone->title, 0, 255), 'unit_price' => $rate !== null ? ForeignMoney::toRupees($milestone->amount, $rate) : (float) $milestone->amount, 'quantity' => 1]],
                salesTax: $rate === null,
            );

            if ($rate !== null) {
                ForeignPayments::bookBill($sale, $project->currency, $rate, (float) $milestone->amount);
            }

            $milestone->update(['sale_id' => $sale->id, 'billed_at' => now()]);

            return $sale;
        });
    }

    public static function complete(Project $project): void
    {
        DB::transaction(function () use ($project) {
            $project = self::lockActive($project);
            $project->update(['status' => ProjectStatus::Completed, 'completed_at' => now()]);
        });
    }

    /** Cancels it; milestones already billed stay billed (cancel those invoices on their own if they shouldn't stand). */
    public static function cancel(Project $project, ?string $reason): void
    {
        DB::transaction(function () use ($project, $reason) {
            $project = self::lockActive($project);
            $project->update(['status' => ProjectStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null]);
        });
    }

    /** A milestone's invoice was cancelled: the milestone can be billed again. */
    public static function billCancelled(Sale $sale): void
    {
        ProjectMilestone::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null, 'billed_at' => null]);
    }

    /**
     * What a project comes to, has been billed and is still owed on its bills.
     *
     * @return array{value: float, billed: float, unbilled: float, due: float}
     */
    public static function figures(Project $project): array
    {
        $milestones = $project->milestones()->with('sale')->get();
        $value = round((float) $milestones->sum('amount'), 2);
        $billedMilestones = $milestones->filter(fn (ProjectMilestone $m) => $m->isBilled());
        $billed = round((float) $billedMilestones->sum('amount'), 2);
        // In the project's currency, like its milestones.
        $due = round((float) $billedMilestones->sum(fn (ProjectMilestone $m) => $m->sale === null ? 0.0 : ($project->currency !== null ? ForeignPayments::foreignDue($m->sale) : $m->sale->amountDue())), 2);

        return ['value' => $value, 'billed' => $billed, 'unbilled' => round($value - $billed, 2), 'due' => $due];
    }

    /**
     * What a project has made (Company group P2): what its milestones were
     * billed at (before sales tax, in rupees, plus any exchange gain or loss
     * on their payments), less the staff time logged on it at each hour's
     * cost and the expenses tagged to it.
     *
     * @return array{billed: float, exchange: float, hours: float, labour: float, expenses: float, cost: float, profit: float, margin: ?float, byEmployee: list<array{name: string, hours: float, cost: float}>}
     */
    public static function profit(Project $project): array
    {
        $sales = Sale::withoutGlobalScopes()->whereIn('id', $project->milestones()->whereNotNull('sale_id')->select('sale_id'))->get()->reject(fn (Sale $sale) => $sale->isCancelled());
        $billed = round((float) $sales->sum(fn (Sale $sale) => (float) $sale->total - (float) $sale->tax_amount), 2);
        $exchange = round((float) $sales->sum(fn (Sale $sale) => ForeignPayments::gainOnSale($sale)), 2);
        $entries = Timesheet::withoutGlobalScopes()->with('employee')->where('project_id', $project->id)->get();
        $labour = round((float) $entries->sum(fn (Timesheet $entry) => $entry->cost()), 2);
        $expenses = round((float) Expense::withoutGlobalScopes()->where('project_id', $project->id)->where('status', '!=', 'cancelled')->sum('amount'), 2);
        $cost = round($labour + $expenses, 2);
        $income = round($billed + $exchange, 2);

        return [
            'billed' => $billed,
            'exchange' => $exchange,
            'hours' => round((float) $entries->sum('hours'), 2),
            'labour' => $labour,
            'expenses' => $expenses,
            'cost' => $cost,
            'profit' => round($income - $cost, 2),
            'margin' => $income > 0 ? round(($income - $cost) / $income * 100, 1) : null,
            'byEmployee' => $entries->groupBy('employee_id')->map(fn ($rows) => [
                'name' => $rows->first()->employee?->name ?? 'Former staff',
                'hours' => round((float) $rows->sum('hours'), 2),
                'cost' => round((float) $rows->sum(fn (Timesheet $entry) => $entry->cost()), 2),
            ])->sortByDesc('hours')->values()->all(),
        ];
    }

    /** @return list<array{title: string, amount: float, due_on: ?string}> */
    protected static function milestoneRows(array $milestones, bool $allowNone = false): array
    {
        $rows = [];

        foreach (array_values($milestones) as $i => $row) {
            $title = mb_substr(trim((string) ($row['title'] ?? '')), 0, 150);
            $amount = $row['amount'] ?? '';

            if ($title === '' && ! filled($amount)) {
                continue;
            }

            if ($title === '') {
                throw ValidationException::withMessages(["milestones.{$i}.title" => 'Name each milestone.']);
            }

            if (! is_numeric($amount) || (float) $amount <= 0) {
                throw ValidationException::withMessages(["milestones.{$i}.amount" => 'Enter what '.$title.' bills.']);
            }

            $dueOn = filled($row['due_on'] ?? null) ? (string) $row['due_on'] : null;

            if ($dueOn !== null && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueOn)) {
                throw ValidationException::withMessages(["milestones.{$i}.due_on" => 'Enter a date.']);
            }

            $rows[] = ['title' => $title, 'amount' => round((float) $amount, 2), 'due_on' => $dueOn];
        }

        if ($rows === [] && ! $allowNone) {
            throw ValidationException::withMessages(['milestones' => 'Add at least one milestone: what is billed, and how much.']);
        }

        return $rows;
    }

    protected static function lockActive(Project $project): Project
    {
        $project = Project::withoutGlobalScopes()->whereKey($project->id)->lockForUpdate()->firstOrFail();

        if (! $project->isActive()) {
            throw ValidationException::withMessages(['milestone' => 'This project is '.mb_strtolower($project->status->label()).'.']);
        }

        return $project;
    }
}
