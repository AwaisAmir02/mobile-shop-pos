<?php

namespace App\Ledger\Builders;

use App\Enums\RecordStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\EntryBuilder;
use App\Ledger\Line;
use Illuminate\Database\Eloquent\Model;

class ExpenseBuilder implements EntryBuilder
{
    public function lines(Model $document): array
    {
        // A paid salary posts from its payslip, and a written-off advance from its advance: no cash moved for that one. Posting both would count them twice.
        if ($document->status === RecordStatus::Cancelled || $document->payslip_id !== null || $document->employee_advance_id !== null) {
            return [];
        }

        // Spare parts used on a machine were paid for when bought: they leave Inventory, not cash.
        if ($document->maintenance_job_id !== null) {
            return [
                Line::debit(Chart::REPAIRS_MAINTENANCE, $document->amount, $document->expense_date, $document->branch_id),
                Line::credit(Chart::INVENTORY, $document->amount, $document->expense_date, $document->branch_id),
            ];
        }

        // A franchise's share was a cost the day it was earned (FranchiseEntryBuilder): paying it settles what is owed.
        return [
            Line::debit($document->franchise_id !== null ? Chart::FRANCHISE_OWED : Chart::EXPENSES, $document->amount, $document->expense_date, $document->branch_id),
            Line::credit(Chart::paidThrough($document->payment_method, $document->shop_account_id), $document->amount, $document->expense_date, $document->branch_id),
        ];
    }

    public function description(Model $document): string
    {
        return 'Expense: '.$document->description;
    }
}
