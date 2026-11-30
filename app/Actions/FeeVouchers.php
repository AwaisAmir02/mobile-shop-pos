<?php

namespace App\Actions;

use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\StudentStatus;
use App\Models\ClassFee;
use App\Models\Customer;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeVoucher;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Shop;
use App\Models\Student;
use App\Models\StudentFee;
use App\Models\TransportRoute;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fee vouchers (Education group): one per family per month, issued in bulk
 * for a class or the whole school. Underneath, a voucher is a Sale (source
 * fee_voucher) whose lines are fee lines (SaleLineKind::Fee, through
 * ServiceLines), so what the family owes, pays, is reminded of and sees on
 * their link works exactly as for any bill, and Receive Payment pays the
 * oldest voucher first.
 *
 * What goes on a family's voucher for a month:
 * - for each child studying (admitted by the month's end), every fee head
 *   due that month (monthly, or in its chosen months) at the child's own
 *   amount (StudentFee) or else the class amount (ClassFee), with the child's
 *   concession % off heads that allow it; a head already billed to that
 *   child for that month is never billed again;
 *   on a transport route, the Transport head is the route's monthly fee
 *   (unless the child has an own amount for it);
 * - for each academy batch the child is in that month (Batches::billedIn),
 *   its monthly fee as a line with the batch on it (batch_id, for the
 *   teacher's fee share), with the child's concession % off it too; never
 *   billed twice for the same month either;
 * - every charge waiting for the family (FeeCharge): one-off charges and
 *   late fines as lines, concessions off the voucher as its discount;
 * - with a late fine set, one fine for each earlier voucher past its due
 *   date and still unpaid (once per voucher).
 *
 * Unpaid arrears are not billed again: they are already bills. The printed
 * voucher shows them as previous dues and the total payable.
 *
 * Changing a voucher already issued (a bill can't be edited): a fine,
 * concession or charge is a FeeCharge. If nothing has been paid on the
 * voucher it is reissued at once (cancelled and issued again for the same
 * month and dates, with the change); once money is on it, the change waits
 * for the family's next voucher.
 *
 * Fee lines carry the head and month only ("Tuition fee · Nov 2026"), never
 * the child's name: the child is student_id on the line, so the parent's
 * forwardable link shows no names, and erasing a student leaves the bills
 * intact.
 */
class FeeVouchers
{
    /**
     * What generate() would issue, without issuing anything.
     *
     * @param  list<int>|null  $sectionIds  null = the whole school
     * @return Collection<int, array{family: Customer, students: Collection, lines: list<array>, discount: float, total: float}>
     */
    public static function preview(int $shopId, string $period, ?array $sectionIds, string $issuedOn): Collection
    {
        $month = self::month($period);

        return self::families($shopId, $sectionIds)
            ->map(fn (Customer $family) => self::compose($family, $month, $issuedOn))
            ->filter()
            ->values();
    }

    /**
     * Issues the month's voucher to every family with a child in these
     * sections (the whole family is billed together, siblings in other
     * classes too). Families with nothing due are skipped.
     *
     * @param  list<int>|null  $sectionIds
     * @return array{issued: int, total: float}
     */
    public static function generate(int $shopId, string $period, ?array $sectionIds, string $issuedOn, string $dueOn, ?int $userId): array
    {
        $month = self::month($period);
        self::assertDates($issuedOn, $dueOn);
        $issued = 0;
        $total = 0.0;

        foreach (self::families($shopId, $sectionIds) as $family) {
            $voucher = self::issueFor($family, $month, $issuedOn, $dueOn, $userId);

            if ($voucher !== null) {
                $issued++;
                $total += $voucher->total();
            }
        }

        return ['issued' => $issued, 'total' => round($total, 2)];
    }

    /** One family's voucher for the month, or null when nothing is due. */
    public static function issueFor(Customer $family, CarbonImmutable $month, string $issuedOn, string $dueOn, ?int $userId, ?FeeVoucher $replaces = null): ?FeeVoucher
    {
        return DB::transaction(function () use ($family, $month, $issuedOn, $dueOn, $userId, $replaces) {
            // One voucher run at a time per family, so two can't bill the same month twice.
            $family = Customer::withoutGlobalScopes()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            self::fineOverdue($family, $issuedOn, $userId);
            $plan = self::compose($family, $month, $issuedOn);

            if ($plan === null) {
                return null;
            }

            $sale = CreateSale::handle(
                lines: [],
                invoiceDiscount: $plan['discount'],
                customerId: $family->id,
                userId: $userId,
                saleDate: $issuedOn,
                amountPaid: 0,
                shopId: $family->shop_id,
                attributes: ['source' => SaleSource::FeeVoucher, 'due_date' => $dueOn],
                services: $plan['lines'],
            );

            $voucher = new FeeVoucher([
                'sale_id' => $sale->id,
                'customer_id' => $family->id,
                'period' => $month->toDateString(),
                'issued_on' => $issuedOn,
                'due_on' => $dueOn,
                'replaces_voucher_id' => $replaces?->id,
                'user_id' => $userId,
            ]);
            $voucher->shop_id = $family->shop_id;
            $voucher->branch_id = $sale->branch_id;
            $voucher->save();

            FeeCharge::withoutGlobalScopes()->whereIn('id', $plan['charge_ids'])->update(['status' => FeeChargeStatus::Billed->value, 'sale_id' => $sale->id]);

            return $voucher;
        });
    }

    /** Whether a voucher can still be reissued: standing, with no money on it. */
    public static function canReissue(FeeVoucher $voucher): bool
    {
        $voucher->loadMissing('sale');

        return ! $voucher->isCancelled() && $voucher->paid() <= 0;
    }

    /**
     * Cancels an unpaid voucher and issues it again for the same month and
     * dates, picking up what changed (a fine, a concession, a new child, new
     * amounts). Returns the new voucher, or null when nothing is left to bill.
     */
    public static function reissue(FeeVoucher $voucher, ?int $userId): ?FeeVoucher
    {
        return DB::transaction(function () use ($voucher, $userId) {
            $voucher = FeeVoucher::withoutGlobalScopes()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();

            if (! self::canReissue($voucher)) {
                throw ValidationException::withMessages(['voucher' => 'Only a voucher with nothing paid on it can be reissued. A change now goes on the family\'s next voucher.']);
            }

            CancelSale::handle($voucher->sale, $userId, 'Fee voucher '.$voucher->number().' reissued');

            return self::issueFor(Customer::withoutGlobalScopes()->findOrFail($voucher->customer_id), CarbonImmutable::parse($voucher->period), $voucher->issued_on->toDateString(), $voucher->due_on->toDateString(), $userId, $voucher);
        });
    }

    /**
     * Cancels a voucher with nothing paid on it (its bill). What it billed can
     * be billed again; charges on it wait for the next voucher. One with money
     * on it stays: cancelling a bill treats its money as handed back, which a
     * school's fee never is. Change it with a concession instead.
     */
    public static function cancel(FeeVoucher $voucher, string $reason, ?int $userId): void
    {
        if (! self::canReissue($voucher)) {
            throw ValidationException::withMessages(['cancelReason' => $voucher->isCancelled() ? 'This voucher is already cancelled.' : "Money is paid on this voucher, so it can't be cancelled. Give a concession instead; it comes off the family's next voucher."]);
        }

        CancelSale::handle($voucher->sale, $userId, trim($reason) !== '' ? $reason : 'Fee voucher '.$voucher->number().' cancelled');
    }

    /**
     * A fine, concession or charge for a family, optionally for one child and
     * fee head. Given a voucher with nothing paid on it, that voucher is
     * reissued with it straight away.
     *
     * @return array{charge: FeeCharge, voucher: ?FeeVoucher} voucher: the reissued one, if any
     */
    public static function addCharge(Customer $family, FeeChargeKind $kind, float $amount, string $description, ?int $studentId, ?int $feeHeadId, ?int $userId, ?FeeVoucher $applyTo = null): array
    {
        $amount = round($amount, 2);
        $description = trim($description);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['chargeAmount' => 'Enter an amount above zero.']);
        }

        if ($description === '') {
            throw ValidationException::withMessages(['chargeDescription' => 'Say what it is for.']);
        }

        if ($studentId !== null && ! Student::withoutGlobalScopes()->where('customer_id', $family->id)->whereKey($studentId)->exists()) {
            throw ValidationException::withMessages(['chargeStudent' => 'Choose one of this family\'s children.']);
        }

        if ($feeHeadId !== null && ! FeeHead::withoutGlobalScopes()->where('shop_id', $family->shop_id)->whereKey($feeHeadId)->exists()) {
            throw ValidationException::withMessages(['chargeHead' => 'Choose one of your fee heads.']);
        }

        return DB::transaction(function () use ($family, $kind, $amount, $description, $studentId, $feeHeadId, $userId, $applyTo) {
            $charge = new FeeCharge([
                'customer_id' => $family->id,
                'student_id' => $studentId,
                'kind' => $kind,
                'fee_head_id' => $feeHeadId,
                'description' => mb_substr($description, 0, 120),
                'amount' => $amount,
                'user_id' => $userId,
            ]);
            $charge->shop_id = $family->shop_id;
            $charge->save();

            $voucher = $applyTo !== null && $applyTo->customer_id === $family->id && self::canReissue($applyTo)
                ? self::reissue($applyTo, $userId)
                : null;

            return ['charge' => $charge, 'voucher' => $voucher];
        });
    }

    public static function cancelCharge(FeeCharge $charge): void
    {
        if (! $charge->isPending()) {
            throw ValidationException::withMessages(['charge' => 'This is already on a voucher. Reissue or cancel that voucher to change it.']);
        }

        $charge->update(['status' => FeeChargeStatus::Cancelled]);
    }

    /**
     * Called by CancelSale (through ServiceLines::cancelWith), wherever the
     * cancel comes from: a fee voucher with money on it is never cancelled
     * (see cancel()); otherwise what it billed waits for the next one again.
     */
    public static function billCancelled(Sale $sale): void
    {
        if ($sale->source === SaleSource::FeeVoucher && round((float) $sale->payments()->sum('amount'), 2) > 0) {
            throw ValidationException::withMessages(['cancelReason' => "Money is paid on this fee voucher, so it can't be cancelled. Give a concession on the family's next voucher instead."]);
        }

        FeeCharge::withoutGlobalScopes()->where('sale_id', $sale->id)->where('status', FeeChargeStatus::Billed->value)
            ->update(['status' => FeeChargeStatus::Pending->value, 'sale_id' => null]);
    }

    /** The default due date: the shop's due day in the voucher's month (or the issue day, if that is later). */
    public static function defaultDueOn(Shop $shop, string $period, string $issuedOn): string
    {
        $month = self::month($period);
        $due = $month->day(min(max(1, (int) $shop->fee_due_day), $month->daysInMonth));

        return max($due->toDateString(), CarbonImmutable::parse($issuedOn)->toDateString());
    }

    /**
     * Families with a child studying in these sections.
     *
     * @return Collection<int, Customer>
     */
    public static function families(int $shopId, ?array $sectionIds): Collection
    {
        $ids = Student::withoutGlobalScopes()->where('shop_id', $shopId)->where('status', StudentStatus::Active->value)
            ->when($sectionIds !== null, fn ($q) => $q->whereIn('class_section_id', $sectionIds))
            ->distinct()->pluck('customer_id');

        return Customer::withoutGlobalScopes()->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * What one family's voucher for the month holds, or null when nothing is due.
     *
     * @return array{family: Customer, students: Collection, lines: list<array>, discount: float, total: float, charge_ids: list<int>}|null
     */
    public static function compose(Customer $family, CarbonImmutable $month, string $issuedOn): ?array
    {
        $students = Student::withoutGlobalScopes()->with('section')
            ->where('customer_id', $family->id)
            ->where('status', StudentStatus::Active->value)
            ->where('admitted_on', '<=', $month->endOfMonth()->toDateString())
            ->orderBy('admitted_on')->orderBy('id')
            ->get();

        $period = $month->toDateString();
        $label = $month->format('M Y');
        $heads = FeeHead::withoutGlobalScopes()->where('shop_id', $family->shop_id)->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        $classIds = $students->map(fn (Student $s) => $s->section?->school_class_id)->filter()->unique()->all();
        $classFees = ClassFee::withoutGlobalScopes()->whereIn('school_class_id', $classIds)->get()->groupBy('school_class_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $overrides = StudentFee::withoutGlobalScopes()->whereIn('student_id', $students->pluck('id'))->get()->groupBy('student_id')->map(fn ($rows) => $rows->pluck('amount', 'fee_head_id'));
        $billed = self::alreadyBilled($students->pluck('id')->all(), $period);
        $hasBatches = \App\Models\Batch::withoutGlobalScopes()->where('shop_id', $family->shop_id)->exists();
        $routes = TransportRoute::withoutGlobalScopes()->whereIn('id', $students->pluck('transport_route_id')->filter()->unique())->where('is_active', true)->get()->keyBy('id');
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

                $discount = $own === null && $head->concession_applies && (float) $student->concession_percent > 0
                    ? round($amount * min(100.0, (float) $student->concession_percent) / 100, 2)
                    : 0.0;

                $lines[] = self::line($head->name.' · '.$label, $amount, $discount, $student->id, $head->id, $period);
            }

            foreach ($hasBatches ? Batches::billedIn($student, $month) : [] as $batch) {
                $amount = round((float) $batch->monthly_fee, 2);

                if ($amount <= 0 || isset($billed[$student->id.':batch:'.$batch->id])) {
                    continue;
                }

                $discount = (float) $student->concession_percent > 0 ? round($amount * min(100.0, (float) $student->concession_percent) / 100, 2) : 0.0;
                $lines[] = self::line(Batches::lineName($batch).' · '.$label, $amount, $discount, $student->id, null, $period, $batch->id);
            }
        }

        $chargeIds = [];
        $discount = 0.0;
        $charges = FeeCharge::withoutGlobalScopes()->where('customer_id', $family->id)->where('status', FeeChargeStatus::Pending->value)->orderBy('id')->get();

        foreach ($charges->reject(fn (FeeCharge $c) => $c->kind->reduces()) as $charge) {
            $lines[] = self::line($charge->description, (float) $charge->amount, 0.0, $charge->student_id, $charge->fee_head_id, $period);
            $chargeIds[] = $charge->id;
        }

        if ($lines === []) {
            return null;
        }

        $subtotal = round(array_sum(array_map(fn (array $l) => $l['unit_price'] - $l['discount'], $lines)), 2);

        // A concession comes off the voucher whole, while it fits; the rest wait for a later one.
        foreach ($charges->filter(fn (FeeCharge $c) => $c->kind->reduces()) as $concession) {
            if (round($discount + (float) $concession->amount, 2) <= $subtotal) {
                $discount = round($discount + (float) $concession->amount, 2);
                $chargeIds[] = $concession->id;
            }
        }

        return [
            'family' => $family,
            'students' => $students,
            'lines' => $lines,
            'discount' => $discount,
            'total' => round($subtotal - $discount, 2),
            'charge_ids' => $chargeIds,
        ];
    }

    /**
     * With a late fine set: one fine, waiting for this voucher, for each
     * earlier voucher of the family past its due date and still unpaid. Each
     * voucher is fined once (fined_at).
     */
    protected static function fineOverdue(Customer $family, string $issuedOn, ?int $userId): void
    {
        $fine = round((float) Shop::whereKey($family->shop_id)->value('fee_late_fine'), 2);

        if ($fine <= 0) {
            return;
        }

        $overdue = FeeVoucher::withoutGlobalScopes()->with('sale')
            ->where('customer_id', $family->id)
            ->whereNull('fined_at')
            ->where('due_on', '<', $issuedOn)
            ->orderBy('id')
            ->get()
            ->filter(fn (FeeVoucher $v) => $v->amountDue() > 0);

        foreach ($overdue as $voucher) {
            $charge = new FeeCharge([
                'customer_id' => $family->id,
                'kind' => FeeChargeKind::Fine,
                'description' => 'Late fine: '.$voucher->number().' ('.$voucher->period->format('M Y').')',
                'amount' => $fine,
                'fee_voucher_id' => $voucher->id,
                'user_id' => $userId,
            ]);
            $charge->shop_id = $family->shop_id;
            $charge->save();
            $voucher->forceFill(['fined_at' => now()])->save();
        }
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

    protected static function line(string $name, float $amount, float $discount, ?int $studentId, ?int $headId, string $period, ?int $batchId = null): array
    {
        return ['kind' => SaleLineKind::Fee->value, 'name' => $name, 'unit_price' => round($amount, 2), 'quantity' => 1, 'discount' => $discount, 'student_id' => $studentId, 'fee_head_id' => $headId, 'fee_period' => $period, 'batch_id' => $batchId];
    }

    public static function month(string $period): CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m', substr($period, 0, 7));
        } catch (\Throwable) {
            throw ValidationException::withMessages(['period' => 'Choose the month.']);
        }
    }

    protected static function assertDates(string $issuedOn, string $dueOn): void
    {
        try {
            $issued = CarbonImmutable::parse($issuedOn);
            $due = CarbonImmutable::parse($dueOn);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['dueOn' => 'Choose the issue and due dates.']);
        }

        if ($due->lt($issued->startOfDay())) {
            throw ValidationException::withMessages(['dueOn' => 'The due date can\'t be before the issue date.']);
        }
    }
}
