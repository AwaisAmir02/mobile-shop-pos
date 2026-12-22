<?php

namespace App\Actions;

use App\Enums\RecordStatus;
use App\Enums\RevisionAction;
use App\Models\Expense;
use App\Models\ModuleRevision;
use App\Models\Scopes\ExcludesCancelledScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancelExpense
{
    public static function handle(Expense $expense, ?int $userId, ?string $reason = null, bool $fromPayslip = false, bool $fromOwner = false): Expense
    {
        return DB::transaction(function () use ($expense, $userId, $reason, $fromPayslip, $fromOwner) {
            $expense = Expense::withoutGlobalScope(ExcludesCancelledScope::class)->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($expense->isCancelled()) {
                throw new \RuntimeException('This expense has already been cancelled.');
            }

            if (($expense->payslip_id !== null || $expense->employee_advance_id !== null) && ! $fromPayslip) {
                throw ValidationException::withMessages(['cancelReason' => 'This is a salary from Payroll. Cancel the payslip there instead.']);
            }

            // Made with a record of its own (fromOwner: that record is cancelling it).
            if ($expense->cod_deposit_id !== null && ! $fromOwner) {
                throw ValidationException::withMessages(['cancelReason' => 'These are a partner courier\'s charges. Cancel the deposit under COD Cash instead.']);
            }

            if ($expense->maintenance_job_id !== null && ! $fromOwner) {
                throw ValidationException::withMessages(['cancelReason' => 'These are spare parts used on a machine. Undo them on the maintenance job instead.']);
            }

            if ($expense->franchise_id !== null && ! $fromOwner) {
                throw ValidationException::withMessages(['cancelReason' => 'This was paid to a franchise. Cancel it on their account under Franchises instead.']);
            }

            $snapshot = [
                'description' => $expense->description,
                'amount' => (float) $expense->amount,
                'expense_date' => $expense->expense_date->toDateString(),
            ];

            $expense->update([
                'status' => RecordStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancel_reason' => $reason !== '' ? $reason : null,
            ]);

            ModuleRevision::create([
                'shop_id' => $expense->shop_id,
                'revisionable_type' => Expense::class,
                'revisionable_id' => $expense->id,
                'action' => RevisionAction::Cancelled,
                'user_id' => $userId,
                'reason' => $reason !== '' ? $reason : null,
                'snapshot' => $snapshot,
                'created_at' => now(),
            ]);

            return $expense;
        });
    }
}
