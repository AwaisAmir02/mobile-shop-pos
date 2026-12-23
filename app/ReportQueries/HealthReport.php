<?php

namespace App\ReportQueries;

use App\Enums\SaleStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A clinic's or hospital's takings in a period, from the bills themselves:
 * OPD is every bill a visit made, IPD every bill marked with an admission,
 * each counted once, by the department of the visit or admission, and OPD
 * by doctor too. Cancelled bills don't count. Dates are the bill's date.
 */
class HealthReport
{
    public function __construct(
        protected int $shopId,
        protected string $from,
        protected string $to,
    ) {}

    /** @return Collection<int, object{department: ?string, opd: float, ipd: float, visits: int, admissions: int}> */
    public function byDepartment(): Collection
    {
        $opd = $this->sales()->join('visits', 'visits.sale_id', '=', 'sales.id')
            ->selectRaw('visits.department_id as department_id, SUM(sales.total) as amount, COUNT(DISTINCT visits.id) as records')
            ->groupBy('visits.department_id')->get()->keyBy('department_id');
        $ipd = $this->sales()->join('admissions', 'admissions.id', '=', 'sales.admission_id')
            ->selectRaw('admissions.department_id as department_id, SUM(sales.total) as amount, COUNT(DISTINCT admissions.id) as records')
            ->groupBy('admissions.department_id')->get()->keyBy('department_id');
        $names = DB::table('departments')->where('shop_id', $this->shopId)->pluck('name', 'id');

        return $opd->keys()->merge($ipd->keys())->unique()->map(fn ($id) => (object) [
            'department' => $id ? ($names[$id] ?? 'Department') : null,
            'opd' => round((float) ($opd[$id]->amount ?? 0), 2),
            'ipd' => round((float) ($ipd[$id]->amount ?? 0), 2),
            'visits' => (int) ($opd[$id]->records ?? 0),
            'admissions' => (int) ($ipd[$id]->records ?? 0),
        ])->sortByDesc(fn ($row) => $row->opd + $row->ipd)->values();
    }

    /** @return Collection<int, object{doctor: string, visits: int, amount: float}> */
    public function opdByDoctor(): Collection
    {
        return $this->sales()->join('visits', 'visits.sale_id', '=', 'sales.id')
            ->leftJoin('employees', 'employees.id', '=', 'visits.employee_id')
            ->selectRaw('COALESCE(employees.name, ?) as doctor, COUNT(DISTINCT visits.id) as visits, SUM(sales.total) as amount', ['No doctor'])
            ->groupBy('employees.id', 'employees.name')->orderByDesc('amount')->get()
            ->map(fn ($row) => (object) ['doctor' => $row->doctor, 'visits' => (int) $row->visits, 'amount' => round((float) $row->amount, 2)]);
    }

    protected function sales(): Builder
    {
        return DB::table('sales')->where('sales.shop_id', $this->shopId)->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->when($this->from !== '', fn ($q) => $q->whereDate('sales.created_at', '>=', $this->from))
            ->when($this->to !== '', fn ($q) => $q->whereDate('sales.created_at', '<=', $this->to));
    }
}
