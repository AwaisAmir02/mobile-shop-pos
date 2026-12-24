<?php

namespace App\Actions;

use App\Enums\SaleLineKind;
use App\Enums\SaleStatus;
use App\Models\Batch;
use App\Models\ClassFee;
use App\Models\Customer;
use App\Models\FeeHead;
use App\Models\SaleItem;
use App\Models\Student;
use App\Models\StudentFee;
use App\Models\TransportRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The fee lines a monthly voucher bills (FeeVouchers::compose), and the shape
 * every fee line takes, monthly or a semester's (SemesterFees).
 */
class FeeLines
{
    /**
     * The month's fee lines for the family's children in annual classes.
     *
     * @param  Collection<int, Student>  $students
     * @return list<array>
     */
    public static function monthly(Customer $family, Collection $students, CarbonImmutable $month): array
    {
        if ($students->isEmpty()) {
            return [];
        }

        $period = $month->toDateString();
        $label = $month->format('M Y');
        $heads = FeeHead::withoutGlobalScopes()->where('shop_id', $family->shop_id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        $classIds = $students->map(fn (Student $s) => $s->section?->school_class_id)->filter()->unique()->all();
        $classFees = ClassFee::withoutGlobalScopes()->whereIn('school_class_id', $classIds)->get()
            ->groupBy('school_class_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $overrides = StudentFee::withoutGlobalScopes()->whereIn('student_id', $students->pluck('id'))->get()
            ->groupBy('student_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $billed = self::alreadyBilled($students->pluck('id')->all(), $period);
        $hasBatches = Batch::withoutGlobalScopes()->where('shop_id', $family->shop_id)->exists();
        $routes = TransportRoute::withoutGlobalScopes()->whereIn('id', $students->pluck('transport_route_id')->filter()->unique())
            ->where('is_active', true)->get()->keyBy('id');
        $lines = [];

        foreach ($students as $student) {
            foreach ($heads as $head) {
                if (! $head->dueIn($month->month) || isset($billed[$student->id.':'.$head->id])) {
                    continue;
                }

                $own = $overrides->get($student->id)?->get($head->id);
                $route = $head->for_transport && $student->transport_route_id !== null ? $routes->get($student->transport_route_id) : null;
                $amount = round((float) ($own ?? $route?->monthly_fee ?? $classFees->get($student->section?->school_class_id)?->get($head->id) ?? 0), 2);

                if ($amount <= 0) {
                    continue;
                }

                $discount = $own === null && $head->concession_applies ? self::concession($student, $amount) : 0.0;
                $lines[] = self::line($head->name.' · '.$label, $amount, $discount, $student->id, $head->id, $period);
            }

            foreach ($hasBatches ? Batches::billedIn($student, $month) : [] as $batch) {
                $amount = round((float) $batch->monthly_fee, 2);

                if ($amount <= 0 || isset($billed[$student->id.':batch:'.$batch->id])) {
                    continue;
                }

                $lines[] = self::line(Batches::lineName($batch).' · '.$label, $amount, self::concession($student, $amount), $student->id, null, $period, $batch->id);
            }
        }

        return $lines;
    }

    /** The student's concession % of an amount. */
    public static function concession(Student $student, float $amount): float
    {
        return (float) $student->concession_percent > 0 ? round($amount * min(100.0, (float) $student->concession_percent) / 100, 2) : 0.0;
    }

    /** @return array<string, true> "studentId:headId" and "studentId:batch:batchId" already on a standing voucher for the month */
    protected static function alreadyBilled(array $studentIds, string $period): array
    {
        if ($studentIds === []) {
            return [];
        }

        return SaleItem::withoutGlobalScopes()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', '!=', SaleStatus::Cancelled->value)
            ->where('sale_items.line_kind', SaleLineKind::Fee->value)
            ->whereIn('sale_items.student_id', $studentIds)
            ->whereDate('sale_items.fee_period', $period)
            ->where(fn ($q) => $q->whereNotNull('sale_items.fee_head_id')->orWhereNotNull('sale_items.batch_id'))
            ->get(['sale_items.student_id', 'sale_items.fee_head_id', 'sale_items.batch_id'])
            ->mapWithKeys(fn ($row) => [$row->batch_id !== null ? $row->student_id.':batch:'.$row->batch_id : $row->student_id.':'.$row->fee_head_id => true])
            ->all();
    }

    public static function line(string $name, float $amount, float $discount, ?int $studentId, ?int $headId, string $period, ?int $batchId = null): array
    {
        return [
            'kind' => SaleLineKind::Fee->value,
            'name' => $name,
            'unit_price' => round($amount, 2),
            'quantity' => 1,
            'discount' => $discount,
            'student_id' => $studentId,
            'fee_head_id' => $headId,
            'fee_period' => $period,
            'batch_id' => $batchId,
        ];
    }
}
