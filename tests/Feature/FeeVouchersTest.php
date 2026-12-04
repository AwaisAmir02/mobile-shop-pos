<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CustomerPayments;
use App\Actions\FeeVouchers;
use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Enums\LimitKey;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Models\FeeCharge;
use App\Models\FeeVoucher;
use App\Models\Sale;
use App\ReportQueries\FeeDefaulters;
use App\ReportQueries\FeeVoucherRegister;
use App\ReportQueries\SalesReport;
use App\Services\Billing\Entitlements;
use App\Services\FeeVoucherPdfService;
use App\Support\CustomerDuesStatement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/** Fee vouchers: one per family per month, as Sales underneath, with fines and concessions after issue. */
class FeeVouchersTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    protected function issue(string $period = '2026-11', ?array $sections = null, string $issued = '2026-11-10', string $due = '2026-11-20'): array
    {
        return FeeVouchers::generate($this->shop->id, $period, $sections, $issued, $due, $this->owner->id);
    }

    protected function voucherOf(\App\Models\Customer $family, string $period = '2026-11-01'): FeeVoucher
    {
        return FeeVoucher::where('customer_id', $family->id)->whereDate('period', $period)->latest('id')->firstOrFail();
    }

    public function test_one_voucher_per_family_with_each_childs_fees_and_no_names_on_the_lines(): void
    {
        $this->assertSame(['issued' => 2, 'total' => 9500.0], $this->issue());

        $khan = $this->voucherOf($this->khan);
        $this->assertSame(6500.0, $khan->total());
        $this->assertSame(SaleSource::FeeVoucher, $khan->sale->source);
        $this->assertSame('2026-11-20', $khan->sale->due_date->toDateString());
        $lines = $khan->items()->get();
        $this->assertSame([$this->ali->id, $this->sara->id], $lines->pluck('student_id')->all());
        $this->assertSame(['Tuition fee · Nov 2026', 'Tuition fee · Nov 2026'], $lines->pluck('product_name')->all());
        $this->assertSame([SaleLineKind::Fee, SaleLineKind::Fee], $lines->pluck('line_kind')->all());
        $this->assertSame(0.0, (float) $lines->sum('cost_price'));
    }

    public function test_a_child_is_never_billed_twice_for_a_month_and_a_class_run_bills_the_whole_family(): void
    {
        // Issuing Class 6 alone bills Sara's family, Ali included.
        $this->assertSame(['issued' => 1, 'total' => 6500.0], $this->issue(sections: [$this->six->id]));
        $this->assertSame(['issued' => 1, 'total' => 3000.0], $this->issue());
        $this->assertSame(['issued' => 0, 'total' => 0.0], $this->issue());
        $this->assertSame(1, FeeVoucher::where('customer_id', $this->khan->id)->count());
    }

    public function test_set_month_heads_concession_and_own_amounts(): void
    {
        $this->ali->update(['concession_percent' => 50]);
        \App\Actions\Students::setFeeOverrides($this->hamza, [$this->transport->id => 1500, $this->tuition->id => 2500]);

        $this->issue('2027-04', issued: '2027-04-01', due: '2027-04-10');

        $khan = $this->voucherOf($this->khan, '2027-04-01');
        // Ali: tuition 3,000 less 50% and annual 2,000 (no concession); Sara: tuition 3,500.
        $this->assertSame(7000.0, $khan->total());
        $this->assertSame(1500.0, (float) $khan->items()->where('student_id', $this->ali->id)->where('fee_head_id', $this->tuition->id)->value('discount_amount'));

        // Hamza's own tuition takes no concession; transport only for him.
        $butt = $this->voucherOf($this->butt, '2027-04-01');
        $this->assertSame(2500.0 + 1500.0 + 2000.0, $butt->total());

        // November has no annual charges.
        $this->issue();
        $this->assertSame(1500.0 + 3500.0, $this->voucherOf($this->khan)->total());
    }

    public function test_a_child_admitted_after_the_month_is_not_billed_and_a_left_child_is_not(): void
    {
        $this->admit('Zara', $this->fiveA, ['customer_id' => $this->khan->id], ['admitted_on' => '2026-12-05']);
        \App\Actions\Students::markLeft($this->hamza, '2026-11-05', 'Moved');

        $this->assertSame(['issued' => 1, 'total' => 6500.0], $this->issue());
    }

    public function test_one_off_heads_ticked_at_admission_go_on_the_next_voucher(): void
    {
        $zara = $this->admit('Zara', $this->fiveA, ['customer_id' => $this->khan->id], oneOffs: [$this->admission->id]);
        $charge = FeeCharge::where('student_id', $zara->id)->firstOrFail();
        $this->assertSame(FeeChargeStatus::Pending, $charge->status);

        $this->issue();
        $khan = $this->voucherOf($this->khan);
        $this->assertSame(6500.0 + 3000.0 + 5000.0, $khan->total());
        $this->assertSame(FeeChargeStatus::Billed, $charge->fresh()->status);
        $this->assertSame($khan->sale_id, $charge->fresh()->sale_id);
    }

    public function test_a_fine_on_an_unpaid_voucher_reissues_it_at_once(): void
    {
        $this->issue();
        $old = $this->voucherOf($this->khan);

        $result = FeeVouchers::addCharge($this->khan, FeeChargeKind::Fine, 200, 'Late fine', null, null, $this->owner->id, $old);

        $this->assertNotNull($result['voucher']);
        $this->assertTrue($old->fresh()->isCancelled());
        $this->assertSame($old->id, $result['voucher']->replaces_voucher_id);
        $this->assertSame(6700.0, $result['voucher']->total());
        $this->assertSame('2026-11-20', $result['voucher']->due_on->toDateString());
        $this->assertSame(6700.0, round(CustomerDuesStatement::for($this->khan)->total(), 2));
    }

    public function test_a_concession_after_money_is_paid_waits_for_the_next_voucher(): void
    {
        $this->issue();
        $voucher = $this->voucherOf($this->khan);
        CustomerPayments::receiveAtCounter($this->khan, 1000, 'cash', null, $this->owner->id);

        $result = FeeVouchers::addCharge($this->khan, FeeChargeKind::Concession, 500, 'Hardship', null, null, $this->owner->id, $voucher->fresh());
        $this->assertNull($result['voucher']);
        $this->assertFalse($voucher->fresh()->isCancelled());
        $this->assertSame(FeeChargeStatus::Pending, $result['charge']->fresh()->status);

        $this->issue('2026-12', issued: '2026-12-01', due: '2026-12-10');
        $december = $this->voucherOf($this->khan, '2026-12-01');
        $this->assertSame(500.0, (float) $december->sale->discount_amount);
        $this->assertSame(6000.0, $december->total());
    }

    public function test_a_late_fine_is_added_once_for_each_overdue_unpaid_voucher(): void
    {
        $this->shop->update(['fee_late_fine' => 300]);
        $this->issue();
        CustomerPayments::receiveAtCounter($this->butt, 3000, 'cash', null, $this->owner->id);

        $this->issue('2026-12', issued: '2026-12-01', due: '2026-12-10');

        $this->assertSame(6500.0 + 300.0, $this->voucherOf($this->khan, '2026-12-01')->total());
        $this->assertSame(3000.0, $this->voucherOf($this->butt, '2026-12-01')->total());
        $this->assertNotNull($this->voucherOf($this->khan)->fresh()->fined_at);

        $this->issue('2027-01', issued: '2027-01-02', due: '2027-01-10');
        // November's fine was taken already; December's is new.
        $this->assertSame(6500.0 + 300.0, $this->voucherOf($this->khan, '2027-01-01')->total());
    }

    public function test_cancelling_a_voucher_is_refused_once_money_is_on_it_wherever_it_comes_from(): void
    {
        $this->issue();
        $voucher = $this->voucherOf($this->khan);
        CustomerPayments::receiveAtCounter($this->khan, 100, 'cash', null, $this->owner->id);

        try {
            FeeVouchers::cancel($voucher->fresh(), 'wrong', $this->owner->id);
            $this->fail('A paid voucher was cancelled.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cancelReason', $e->errors());
        }

        $this->expectException(ValidationException::class);
        CancelSale::handle(Sale::findOrFail($voucher->sale_id), $this->owner->id, 'from the sale page');
    }

    public function test_cancelling_an_unpaid_voucher_lets_its_fees_and_charges_be_billed_again(): void
    {
        FeeVouchers::addCharge($this->khan, FeeChargeKind::Charge, 800, 'Books', $this->ali->id, null, $this->owner->id);
        $this->issue();
        $voucher = $this->voucherOf($this->khan);
        $this->assertSame(7300.0, $voucher->total());

        FeeVouchers::cancel($voucher, 'Wrong amounts', $this->owner->id);
        $this->assertSame(FeeChargeStatus::Pending, FeeCharge::where('description', 'Books')->first()->status);
        $this->assertSame(0.0, round(CustomerDuesStatement::for($this->khan)->total(), 2));

        $this->assertSame(['issued' => 1, 'total' => 7300.0], $this->issue());
    }

    public function test_collection_pays_the_oldest_voucher_first_and_keeps_the_rest_as_advance(): void
    {
        $this->issue();
        $this->issue('2026-12', issued: '2026-12-01', due: '2026-12-10');
        $november = $this->voucherOf($this->khan);
        $december = $this->voucherOf($this->khan, '2026-12-01');

        CustomerPayments::receiveAtCounter($this->khan, 8000, 'cash', null, $this->owner->id);
        $this->assertSame(0.0, $november->fresh()->amountDue());
        $this->assertSame(5000.0, $december->fresh()->amountDue());

        CustomerPayments::receiveAtCounter($this->khan, 6000, 'cash', null, $this->owner->id);
        $this->assertSame(-1000.0, round(CustomerDuesStatement::for($this->khan)->total(), 2));
    }

    public function test_the_register_defaulters_and_class_wise_figures(): void
    {
        $this->issue();
        CustomerPayments::receiveAtCounter($this->khan, 3250, 'cash', null, $this->owner->id);

        $register = new FeeVoucherRegister($this->shop->id, '2026-11');
        $this->assertSame(['count' => 2, 'billed' => 9500.0, 'collected' => 3250.0, 'outstanding' => 6250.0], $register->summary());
        $this->assertSame([$this->khan->id], $register->vouchers('unpaid', $this->class6->id)->pluck('customer_id')->all());
        $this->assertSame('Ali, Sara', $register->vouchers(search: 'Sara')->first()->student_names);

        // Half of Khan's voucher is paid: each child's share is half paid.
        $this->assertEquals([
            ['class' => 'Class 5', 'students' => 2, 'billed' => 6000.0, 'collected' => 1500.0, 'outstanding' => 4500.0],
            ['class' => 'Class 6', 'students' => 1, 'billed' => 3500.0, 'collected' => 1750.0, 'outstanding' => 1750.0],
        ], $register->byClass()->all());

        $this->assertCount(0, (new FeeDefaulters($this->shop->id))->rows('2026-11-20'));
        $rows = (new FeeDefaulters($this->shop->id))->rows('2026-11-21');
        $this->assertSame([$this->khan->id, $this->butt->id], $rows->pluck('family.id')->all());
        $this->assertSame(3250.0, $rows->first()['overdue']);
    }

    public function test_vouchers_stay_off_the_sales_report_and_the_monthly_sales_limit(): void
    {
        $this->issue();

        $this->assertSame(0, (new SalesReport)->query()->count());
        $this->assertSame(0.0, (new SalesReport)->totalRevenue());
        $this->assertSame(0, app(Entitlements::class)->usage($this->shop, LimitKey::SalesPerMonth));
        $this->assertSame(2, Sale::where('source', SaleSource::FeeVoucher->value)->count());

        $summary = app(\App\Services\ShopReportService::class)->summary($this->shop, now()->startOfMonth(), now()->endOfMonth());
        $this->assertSame(9500.0, collect($summary['categories'])->firstWhere('slug', 'fee')['revenue']);
    }

    public function test_vouchers_stay_off_gross_profit_as_they_do_the_sales_report(): void
    {
        $this->issue();

        // Fee lines are service lines with a cost of 0, so counting them would show school fees as 100% profit.
        $this->assertGreaterThan(0, \App\Models\SaleItem::whereHas('sale', fn ($q) => $q->where('source', SaleSource::FeeVoucher->value))->where('cost_price', 0)->count());

        $report = new \App\ReportQueries\ProfitReport('2026-11-01', '2026-11-30');
        $this->assertSame(0.0, $report->totals()['revenue']);
        $this->assertSame(0.0, $report->totals()['grossProfit']);
        $this->assertSame([], $report->byProduct());
        $this->assertSame((new SalesReport('2026-11-01', '2026-11-30'))->totalRevenue(), $report->totals()['revenue']);
    }

    protected function voucherHtml(FeeVoucher $voucher): string
    {
        return view('pdf.fee-voucher', app(FeeVoucherPdfService::class)->viewData(collect([$voucher])))->render();
    }

    public function test_the_printed_voucher_has_no_concession_paid_or_previous_rows_when_they_are_zero(): void
    {
        $this->issue();
        $html = $this->voucherHtml($this->voucherOf($this->khan));

        $this->assertStringNotContainsString('<td>Concession</td>', $html);
        $this->assertStringNotContainsString('<td>Paid on it</td>', $html);
        $this->assertStringNotContainsString('Previous dues', $html);
        $this->assertStringNotContainsString('Advance with the school', $html);
        $this->assertStringContainsString('<td>Total payable</td>', $html);
    }

    public function test_the_printed_voucher_shows_a_concession_and_payment_with_a_minus_the_pdf_font_can_print(): void
    {
        $this->issue();
        // A concession on an unpaid voucher reissues it with the concession on the voucher as a whole.
        $voucher = FeeVouchers::addCharge($this->khan, FeeChargeKind::Concession, 500, 'Hardship', null, null, $this->owner->id, $this->voucherOf($this->khan))['voucher'];
        CustomerPayments::receiveAtCounter($this->khan, 1000, 'cash', null, $this->owner->id);

        $html = $this->voucherHtml($voucher->fresh());

        $this->assertMatchesRegularExpression('#<td>Concession</td><td class="amount">- Rs 500</td>#', $html);
        $this->assertMatchesRegularExpression('#<td>Paid on it</td><td class="amount">- Rs 1,000</td>#', $html);
        $this->assertStringNotContainsString('−', $html, 'U+2212 prints as "?" in the PDF.');
    }

    public function test_the_screens_and_the_printed_voucher(): void
    {
        $this->issue();
        $voucher = $this->voucherOf($this->khan);

        $this->get(route('fee-vouchers.index', ['month' => '2026-11']))->assertOk()->assertSee($voucher->number())->assertSee('Ali, Sara');
        $this->get(route('fee-vouchers.index', ['month' => '2026-11', 'tab' => 'classes']))->assertOk()->assertSee('Class 6');
        $this->get(route('fee-vouchers.show', $voucher))->assertOk()->assertSee('Tuition fee · Nov 2026')->assertSee('Sara');
        $this->get(route('families.show', $this->khan))->assertOk()->assertSee('Ali')->assertSee($voucher->number());
        $this->get(route('fee-setup.index'))->assertOk()->assertSee('Tuition fee');
        $this->get(route('sales.history'))->assertOk()->assertDontSee($voucher->sale->invoiceNumber());

        $pdf = app(FeeVoucherPdfService::class)->render($voucher);
        $this->assertStringStartsWith('%PDF', $pdf);

        Livewire::test('fee-vouchers.index')
            ->call('openIssue')->set('issueMonth', '2026-12')->set('issuedOn', '2026-12-01')->set('dueOn', '2026-12-10')
            ->assertSeeHtml('<strong>2</strong> families will get a voucher')
            ->call('issue')->assertHasNoErrors();
        $this->assertSame(2, FeeVoucher::whereDate('period', '2026-12-01')->count());

        Livewire::test('families.show', ['customer' => $this->khan])
            ->call('openReceive')->set('receiptAmount', '7000')->set('paidFrom', 'cash')->call('receive')->assertHasNoErrors();
        $this->assertSame(0.0, $voucher->fresh()->amountDue());
    }
}
