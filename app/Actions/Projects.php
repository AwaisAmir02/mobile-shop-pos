<?php

namespace App\Actions;

use App\Enums\ProjectStatus;
use App\Enums\SaleLineKind;
use App\Enums\SalePaymentMethod;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\Timesheet;
use App\Models\User;
use App\Support\BatchExpiry;
use App\Support\ForeignMoney;
use App\Support\ProjectScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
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
    public static function create(
        int $shopId, int $customerId, string $name, ?string $startsOn, ?string $dueOn, ?string $note, array $milestones, ?int $userId,
        ?string $currency = null, mixed $exchangeRate = null, mixed $hourlyRate = null,
    ): Project
    {
        // Billed by the hour too, or only by the hour, with no milestones.
        $hourly = ProjectHours::rate($hourlyRate);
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

        $rows = self::milestoneRows($milestones, allowNone: $hourly !== null);

        return DB::transaction(function () use ($shopId, $customer, $name, $startsOn, $dueOn, $note, $rows, $userId, $foreign, $rate, $hourly) {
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
                'hourly_rate' => $hourly,
            ]);

            foreach ($rows as $position => $row) {
                unset($row['id']);
                $project->milestones()->create($row + ['shop_id' => $shopId, 'position' => $position]);
            }

            // Someone who sees only their own projects is on the team of the one they start, or it would vanish on them.
            $creator = $userId !== null ? User::query()->where('shop_id', $shopId)->find($userId) : null;

            if (ProjectScope::limited($creator)) {
                self::setTeam($project, Employee::withoutGlobalScopes()->where('shop_id', $shopId)->where('user_id', $creator->id)->pluck('id')->all());
            }

            return $project->fresh('milestones');
        });
    }

    /**
     * Who works on it: exactly these staff records from now on.
     *
     * @param  list<mixed>  $employeeIds
     */
    public static function setTeam(Project $project, array $employeeIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $employeeIds)));

        if (Employee::withoutGlobalScopes()->where('shop_id', $project->shop_id)->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['team' => 'Choose people from your staff.']);
        }

        $project->members()->syncWithPivotValues($ids, ['shop_id' => $project->shop_id]);
    }

    /**
     * Saves the milestones not billed yet: a row with an id changes that
     * milestone in place (hours logged on it stay on it), a row without one
     * is new, and one left out is removed (its hours stay on the project).
     * Billed ones stay as they are, ahead of the rest.
     *
     * @param  list<array{id?: mixed, title?: mixed, amount?: mixed, due_on?: mixed}>  $milestones
     */
    public static function saveMilestones(Project $project, array $milestones): void
    {
        $rows = self::milestoneRows($milestones, allowNone: true);

        DB::transaction(function () use ($project, $rows) {
            $project = self::lockActive($project);
            $open = $project->milestones()->whereNull('sale_id')->lockForUpdate()->get()->keyBy('id');
            $kept = array_values(array_filter(array_column($rows, 'id')));

            if (array_diff($kept, $open->keys()->all()) !== [] || count($kept) !== count(array_unique($kept))) {
                throw ValidationException::withMessages(['milestone' => 'A milestone here was billed or removed while you were changing it. Close this and open it again.']);
            }

            $project->milestones()->whereNull('sale_id')->whereNotIn('id', $kept)->delete();
            $after = (int) $project->milestones()->whereNotNull('sale_id')->max('position') + 1;

            foreach (array_values($rows) as $i => $row) {
                $id = $row['id'];
                unset($row['id']);
                $row['position'] = $after + $i;

                if ($id !== null) {
                    $open[$id]->update($row);
                } else {
                    $project->milestones()->create($row + ['shop_id' => $project->shop_id]);
                }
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

            // A project that waits for its client bills only what they approved.
            if (Deliverables::needsApproval($project) && ! Deliverables::isReady($milestone->load('deliverables'))) {
                throw ValidationException::withMessages(['milestone' => 'This project is billed only once the client approves. '.$milestone->title.' isn\'t approved yet.']);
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
     * What it comes to and what of that is billed: its milestones, and the hours billed on it. In its currency.
     *
     * @return array{value: float, billed: float}
     */
    public static function value(Project $project): array
    {
        $hours = (float) $project->hourBills->sum('amount');

        return [
            'value' => round((float) $project->milestones->sum('amount') + $hours, 2),
            'billed' => round((float) $project->milestones->filter(fn (ProjectMilestone $m) => $m->isBilled())->sum('amount') + $hours, 2),
        ];
    }

    /**
     * What a project comes to, has been billed and is still owed on its bills.
     *
     * @return array{value: float, billed: float, unbilled: float, due: float}
     */
    public static function figures(Project $project): array
    {
        $project->load(['milestones.sale', 'hourBills.sale']);
        ['value' => $value, 'billed' => $billed] = self::value($project);
        // In the project's currency, like its milestones.
        $due = round((float) $project->milestones->toBase()->concat($project->hourBills)->pluck('sale')->filter()->sum(fn (Sale $sale) => $project->currency !== null ? ForeignPayments::foreignDue($sale) : $sale->amountDue()), 2);

        return ['value' => $value, 'billed' => $billed, 'unbilled' => round($value - $billed, 2), 'due' => $due];
    }

    /**
     * What its invoices came to and what the client has paid on them, sales
     * tax included, in the project's currency. A milestone's own amount is
     * before sales tax, so figures()' billed less due is never what came in.
     * Received leaves out the income tax the client withheld (it is settled
     * by a certificate, not money); credited is anything else that settled
     * part of an invoice, a return. invoiced = received + withheld + credited + due.
     *
     * @param  Collection<int, ProjectMilestone|\App\Models\ProjectHourBill>|null  $bills  its milestones and hour bills with sales already loaded (withCollected)
     * @return array{invoiced: float, tax: float, received: float, withheld: float, credited: float, due: float}
     */
    public static function collected(Project $project, ?Collection $bills = null): array
    {
        $sum = ['invoiced' => 0.0, 'tax' => 0.0, 'received' => 0.0, 'withheld' => 0.0, 'credited' => 0.0, 'due' => 0.0];

        $bills ??= $project->milestones()->with(['sale' => self::withCollected(...)])->get()->toBase()->concat($project->hourBills()->with(['sale' => self::withCollected(...)])->get());

        foreach ($bills as $bill) {
            $sale = $bill->sale;

            if ($sale === null || (float) $sale->total <= 0) {
                continue;
            }

            // A foreign invoice is kept in rupees at its booked rate; show it in its own currency.
            $in = fn (float $rupees) => $project->currency !== null ? round((float) $sale->foreign_total * $rupees / (float) $sale->total, 2) : round($rupees, 2);
            $withheld = $in((float) $sale->payments->where('payment_method', SalePaymentMethod::TaxWithheld)->sum('amount'));
            $received = $in((float) $sale->payments->where('payment_method', '!=', SalePaymentMethod::TaxWithheld)->sum('amount'));
            $due = $in($sale->amountDue());
            $invoiced = $in((float) $sale->total);

            $sum['invoiced'] += $invoiced;
            $sum['tax'] += $in((float) $sale->tax_amount);
            $sum['received'] += $received;
            $sum['withheld'] += $withheld;
            $sum['credited'] += round($invoiced - $received - $withheld - $due, 2);
            $sum['due'] += $due;
        }

        return array_map(fn (float $amount) => round($amount, 2) + 0.0, $sum);
    }

    /** Loads a milestone's sale with what collected() reads, in one query each for a whole list. */
    public static function withCollected(BelongsTo $query): void
    {
        $query->with('payments')->withSum('payments', 'amount')->withSum('returns', 'due_reduction');
    }

    /**
     * What a project has made (Company group P2): what its milestones and
     * hours were billed at (before sales tax, in rupees, plus any exchange gain or loss
     * on their payments), less the staff time logged on it at each hour's
     * cost and the expenses tagged to it.
     *
     * @return array{billed: float, exchange: float, hours: float, labour: float, expenses: float, cost: float, profit: float, margin: ?float, byEmployee: list<array{name: string, hours: float, cost: float}>}
     */
    public static function profit(Project $project): array
    {
        return self::profitOf('project_id', $project->id, $project->milestones()->pluck('sale_id')->concat($project->hourBills()->pluck('sale_id')));
    }

    /**
     * The same for a project or a retainer (Retainers::profit): the invoices
     * given, less the hours and expenses whose $column names it.
     *
     * @param  Collection<int, ?int>  $saleIds
     */
    public static function profitOf(string $column, int $id, Collection $saleIds): array
    {
        $sales = Sale::withoutGlobalScopes()->whereIn('id', $saleIds->filter()->unique()->all())->get()->reject(fn (Sale $sale) => $sale->isCancelled());
        $billed = round((float) $sales->sum(fn (Sale $sale) => (float) $sale->total - (float) $sale->tax_amount), 2);
        $exchange = round((float) $sales->sum(fn (Sale $sale) => ForeignPayments::gainOnSale($sale)), 2);
        $entries = Timesheet::withoutGlobalScopes()->with('employee')->where($column, $id)->get();
        $labour = round((float) $entries->sum(fn (Timesheet $entry) => $entry->cost()), 2);
        $expenses = round((float) Expense::withoutGlobalScopes()->where($column, $id)->where('status', '!=', 'cancelled')->sum('amount'), 2);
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

    /** @return list<array{id: ?int, title: string, amount: float, due_on: ?string}> */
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

            $rows[] = ['id' => filled($row['id'] ?? null) ? (int) $row['id'] : null, 'title' => $title, 'amount' => round((float) $amount, 2), 'due_on' => $dueOn];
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
