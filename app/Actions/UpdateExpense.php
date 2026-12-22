<?php

namespace App\Actions;

use App\Enums\RevisionAction;
use App\Models\Expense;
use App\Models\ModuleRevision;
use App\Models\Scopes\ExcludesCancelledScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateExpense
{
    public static function handle(Expense $expense, string $description, float $amount, string $expenseDate, ?int $userId): Expense
    {
        return DB::transaction(function () use ($expense, $description, $amount, $expenseDate, $userId) {
            $expense = Expense::withoutGlobalScope(ExcludesCancelledScope::class)->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->isCancelled()) {
                throw new \RuntimeException('A cancelled expense cannot be edited.');
            }

            if ($expense->payslip_id !== null || $expense->employee_advance_id !== null) {
                throw ValidationException::withMessages(['editAmount' => 'This is a salary from Payroll. Cancel the payslip there instead.']);
            }

            if ($expense->maintenance_job_id !== null) {
                throw ValidationException::withMessages(['editAmount' => 'These are spare parts used on a machine. Undo them on the maintenance job instead.']);
            }

            if ($expense->cod_deposit_id !== null) {
                throw ValidationException::withMessages(['editAmount' => 'These are a partner courier\'s charges. Cancel the deposit under COD Cash and enter it again.']);
            }

            if ($expense->franchise_id !== null) {
                throw ValidationException::withMessages(['editAmount' => 'This was paid to a franchise. Cancel it on their account under Franchises and enter it again.']);
            }

            $snapshot = [
                'description' => $expense->description,
                'amount' => (float) $expense->amount,
                'expense_date' => $expense->expense_date->toDateString(),
            ];

            $expense->update([
                'description' => $description,
                'amount' => $amount,
                'expense_date' => $expenseDate,
            ]);

            ModuleRevision::create([
                'shop_id' => $expense->shop_id,
                'revisionable_type' => Expense::class,
                'revisionable_id' => $expense->id,
                'action' => RevisionAction::Edited,
                'user_id' => $userId,
                'reason' => null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            return $expense;
        });
    }
}
