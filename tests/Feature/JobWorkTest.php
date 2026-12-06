<?php

namespace Tests\Feature;

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\StartLedger;
use App\Actions\VendorPayments;
use App\Actions\WorkOrders;
use App\Enums\RecipeOwner;
use App\Enums\StockInPaymentSource;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\LedgerAccount;
use App\Models\Vendor;
use App\Models\WorkOrder;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\ManufacturingReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Job work (Company group P2): a work order whose materials go out to a job
 * worker (a vendor) and come back finished, carrying the materials and the
 * job worker's charge, which is owed to them like a purchase. No per-branch
 * stock is involved: the materials are work in progress while they're out.
 */
class JobWorkTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Vendor $stitcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [
            ['product_id' => $this->steel->id, 'quantity' => 20],
            ['product_id' => $this->paint->id, 'quantity' => 0.5],
            ['product_id' => $this->carton->id, 'quantity' => 1],
        ]);
        // The factory's own conversion cost isn't charged on work done outside.
        ProductionRuns::setConversionCost($this->almirah, 2000);
        $this->stitcher = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Ali Fabrication Works']);
    }

    protected function sentOut(int $quantity = 2): WorkOrder
    {
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, $quantity, null, $this->stitcher->id, null, $this->owner->id);
        WorkOrders::issue($order, $quantity, '2026-12-10', $this->owner->id);

        return $order->fresh();
    }

    public function test_the_goods_come_back_carrying_the_materials_and_the_job_workers_charge_which_is_owed(): void
    {
        $order = $this->sentOut();
        $this->assertSame(13660.0, WorkOrders::figures($order)['held']);
        $this->assertSame(0.0, VendorPayments::owed($this->stitcher->id));

        // Back: 2 almirahs, Rs 3,000 for the work. (13,660 + 3,000) / 2 = 8,330 each.
        $run = WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, true, 3000, null, $this->owner->id);
        $batch = $run->batch;

        $this->assertSame([$this->stitcher->id, 3000.0, 8330.0, 0.0, 3000.0], [$batch->vendor_id, (float) $batch->total_cost, (float) $batch->cost_price, (float) $run->conversion_cost, (float) $run->outside_charge]);
        $this->assertSame(3000.0, VendorPayments::owed($this->stitcher->id));
        $this->assertSame(2.0, (float) $this->almirah->fresh()->stock_quantity);

        $row = (new ManufacturingReport('2026-12-01', '2026-12-31'))->costSheet()[0];
        $this->assertSame([13660.0, 3000.0, 8330.0], [$row['materials'], $row['conversion'], $row['unitCost']]);
    }

    public function test_the_charge_is_required_on_a_job_work_completion_and_paying_it_locks_the_completion(): void
    {
        $order = $this->sentOut();

        try {
            WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, true, 'abc', null, $this->owner->id);
            $this->fail('The charge should be checked.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('outsideCharge', $e->errors());
        }

        $run = WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, true, 3000, null, $this->owner->id);
        VendorPayments::payOldestFirst($this->stitcher->id, 1000, StockInPaymentSource::Payment, 'cash', null, $this->owner->id, 'Part payment');

        $this->expectException(ValidationException::class);
        ProductionRuns::cancel($run->fresh(), null, $this->owner->id);
    }

    public function test_the_ledger_owes_the_job_worker_and_inventory_matches_the_batches(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }
        WorkOrders::complete($this->sentOut(), 2, 0, [], '2026-12-10', null, true, 3000, null, $this->owner->id);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));

        $balance = fn (string $code) => round(DB::table('ledger_lines')->where('ledger_account_id', LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id'))->sum('amount_paise') / 100, 2);
        $this->assertSame([0.0, 0.0], [$balance(Chart::WORK_IN_PROGRESS), $balance(Chart::OVERHEAD_ABSORBED)]);
        $this->assertSame(-3000.0, round(DB::table('ledger_lines')->where('ledger_account_id', LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::PAYABLE)->value('id'))->where('party_id', $this->stitcher->id)->sum('amount_paise') / 100, 2));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));
    }

    public function test_the_screen_asks_for_the_job_worker_and_their_charge(): void
    {
        Volt::test('work-orders.index')->call('openForm')
            ->set('productId', (string) $this->almirah->id)->set('quantity', '2')->set('madeBy', 'job_worker')
            ->call('save')->assertHasErrors('jobWorkerId')
            ->set('jobWorkerId', (string) $this->stitcher->id)->call('save')->assertHasNoErrors();

        $order = WorkOrder::sole();
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('Job work by Ali Fabrication Works');

        Volt::test('work-orders.show', ['workOrder' => $order])
            ->set('issueUnits', '2')->call('issue')
            ->assertSee("Job worker's charge (Rs)")
            ->set('made', '2')->set('outsideCharge', '3000')->call('complete')->assertHasNoErrors();

        $this->assertSame(3000.0, VendorPayments::owed($this->stitcher->id));
    }
}
