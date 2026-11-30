<?php

namespace App\ReportQueries;

use App\Enums\StudentStatus;
use App\Models\Customer;
use App\Models\FeeVoucher;
use App\Models\Student;
use App\Support\CustomerDuesStatement;
use Illuminate\Support\Collection;

/**
 * Families behind on fees: at least one fee voucher past its due date and
 * still unpaid. Overdue is what those vouchers still owe; "owes in all" is the
 * family's one dues figure (CustomerDuesStatement), which an advance offsets.
 * Oldest overdue first.
 */
class FeeDefaulters
{
    public function __construct(private readonly int $shopId, private readonly ?array $sectionIds = null) {}

    /** @return Collection<int, array{family: Customer, students: Collection<int, Student>, vouchers: int, overdue: float, oldest: FeeVoucher, owes: float}> */
    public function rows(?string $today = null): Collection
    {
        $today ??= now('Asia/Karachi')->toDateString();

        $overdue = FeeVoucher::withoutGlobalScopes()
            ->with(['sale' => fn ($q) => $q->withoutGlobalScopes()->withSum('payments', 'amount')->withSum('returns', 'due_reduction')])
            ->where('shop_id', $this->shopId)
            ->where('due_on', '<', $today)
            ->when($this->sectionIds !== null, fn ($q) => $q->whereIn('customer_id', Student::withoutGlobalScopes()->whereIn('class_section_id', $this->sectionIds)->where('status', StudentStatus::Active->value)->select('customer_id')))
            ->orderBy('due_on')->orderBy('id')
            ->get()
            ->filter(fn (FeeVoucher $v) => $v->amountDue() > 0)
            ->groupBy('customer_id');

        if ($overdue->isEmpty()) {
            return collect();
        }

        $families = Customer::withoutGlobalScopes()->whereIn('id', $overdue->keys())->get()->keyBy('id');
        $students = Student::withoutGlobalScopes()->with('section.schoolClass')->whereIn('customer_id', $overdue->keys())->where('status', StudentStatus::Active->value)->orderBy('name')->get()->groupBy('customer_id');

        return $overdue->map(fn (Collection $vouchers, int $familyId) => [
            'family' => $families[$familyId],
            'students' => $students->get($familyId, collect()),
            'vouchers' => $vouchers->count(),
            'overdue' => round($vouchers->sum(fn (FeeVoucher $v) => $v->amountDue()), 2),
            'oldest' => $vouchers->first(),
            'owes' => round(max(0.0, CustomerDuesStatement::for($families[$familyId])->total()), 2),
        ])->sortBy(fn (array $row) => $row['oldest']->due_on->toDateString().'-'.$row['oldest']->id)->values();
    }
}
