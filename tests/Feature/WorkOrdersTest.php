<?php

namespace Tests\Feature;

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\StartLedger;
use App\Actions\WorkOrders;
use App\Enums\RecipeOwner;
use App\Enums\StockMovementKind;
use App\Enums\WorkOrderStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\LedgerAccount;
use App\Models\ProductionRun;
use App\Models\Shop;
use App\Models\StockMovement;
use App\Models\User;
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
 * A factory's work orders (Company group P2): planned, materials issued into
 * work in progress (refused when short), extra and returned material, part
 * and final completions carrying their materials and conversion cost, undoing
 * a completion, cancelling, the ledger's Work in Progress, and the screens.
 */
class WorkOrdersTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        // One almirah: 20 kg of steel (Rs 6,000), half a litre of paint (Rs 750) and a carton (Rs 80) = Rs 6,830.
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [
            ['product_id' => $this->steel->id, 'quantity' => 20],
            ['product_id' => $this->paint->id, 'quantity' => 0.5],
            ['product_id' => $this->carton->id, 'quantity' => 1],
        ]);
        ProductionRuns::setConversionCost($this->almirah, 2000);
    }

    protected function order(int $quantity = 4): WorkOrder
    {
        return WorkOrders::create($this->shop->id, $this->almirah->id, $quantity, '2026-12-20', null, 'For Hamza Traders', $this->owner->id);
    }

    protected function stock(): array
    {
        return array_map(fn ($p) => (float) $p->fresh()->stock_quantity, [$this->steel, $this->paint, $this->carton, $this->almirah]);
    }

    public function test_a_planned_order_moves_nothing_and_issuing_holds_the_materials(): void
    {
        $order = $this->order();
        $this->assertSame(['MO-0001', WorkOrderStatus::Planned], [$order->reference(), $order->status]);
        $this->assertSame([100.0, 20.0, 50.0, 0.0], $this->stock());

        WorkOrders::issue($order, 4, '2026-12-10', $this->owner->id);
        WorkOrders::issueExtra($order, $this->steel->id, 2, '2026-12-10', $this->owner->id);

        $this->assertSame([18.0, 18.0, 46.0, 0.0], $this->stock());
        $this->assertSame(WorkOrderStatus::Issued, $order->fresh()->status);
        $this->assertSame(27920.0, WorkOrders::figures($order->fresh())['held']);
        $this->assertSame(4, StockMovement::where('kind', StockMovementKind::MaterialIssued->value)->count());
    }

    public function test_issuing_more_than_stock_or_the_order_is_refused_and_takes_nothing(): void
    {
        $order = $this->order(6);

        try {
            WorkOrders::issue($order, 6, '2026-12-10', $this->owner->id);
            $this->fail('6 almirahs need 120 kg of steel; there are 100.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Steel sheet (needs 120 kg, 100 kg in stock)', $e->errors()['issueUnits'][0]);
        }

        $this->assertSame([100.0, 20.0, 50.0, 0.0], $this->stock());

        $this->expectException(ValidationException::class);
        WorkOrders::issue($this->order(2), 3, '2026-12-10', $this->owner->id);
    }

    public function test_part_and_final_completions_carry_their_materials_and_the_last_takes_what_is_left(): void
    {
        $order = $this->order();
        WorkOrders::issue($order, 4, '2026-12-10', $this->owner->id);
        WorkOrders::issueExtra($order, $this->steel->id, 2, '2026-12-10', $this->owner->id);

        // 2 made: 2 x 6,830 of materials + 2 x 2,000 conversion = 17,660, Rs 8,830 each.
        $first = WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, false, 0, null, $this->owner->id);
        $this->assertSame([13660.0, 4000.0, 8830.0], [(float) $first->total_cost, (float) $first->conversion_cost, (float) $first->batch->cost_price]);
        $this->assertSame(WorkOrderStatus::Issued, $order->fresh()->status);

        // 2 kg of steel weren't needed.
        WorkOrders::returnMaterial($order, $this->steel->id, 2, $this->owner->id);
        $this->assertSame(20.0, (float) $this->steel->fresh()->stock_quantity);

        // The last 2, one rejected: all 13,660 still held + 4,000 conversion on 1 good almirah.
        $last = WorkOrders::complete($order, 2, 1, [['reason' => 'defective', 'quantity' => 1]], '2026-12-10', null, true, 0, null, $this->owner->id);
        $this->assertSame([13660.0, 17660.0], [(float) $last->total_cost, (float) $last->batch->cost_price]);
        $this->assertSame([WorkOrderStatus::Completed, 3.0], [$order->fresh()->status, (float) $this->almirah->fresh()->stock_quantity]);
        $this->assertSame(['issued' => 27320.0, 'completed' => 27320.0, 'held' => 0.0], array_intersect_key(WorkOrders::figures($order->fresh()), array_flip(['issued', 'completed', 'held'])));

        $this->expectException(ValidationException::class);
        WorkOrders::issue($order->fresh(), 1, '2026-12-10', $this->owner->id);
    }

    public function test_undoing_a_completion_holds_its_materials_again_and_cancelling_gives_everything_back(): void
    {
        $order = $this->order(2);
        WorkOrders::issue($order, 2, '2026-12-10', $this->owner->id);
        $run = WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, true, 0, null, $this->owner->id);

        try {
            WorkOrders::cancel($order->fresh(), null, $this->owner->id);
            $this->fail('A completed order should not be cancelled.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('workOrder', $e->errors());
        }

        ProductionRuns::cancel($run, null, $this->owner->id);
        $this->assertSame([WorkOrderStatus::Issued, 13660.0], [$order->fresh()->status, WorkOrders::figures($order->fresh())['held']]);
        $this->assertSame([60.0, 19.0, 48.0, 0.0], $this->stock(), 'Undoing a completion does not put its materials back in stock.');

        WorkOrders::cancel($order->fresh(), 'Client cancelled', $this->owner->id);
        $this->assertSame([100.0, 20.0, 50.0, 0.0], $this->stock());
        $this->assertSame(WorkOrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_work_in_progress_is_held_in_the_ledger_and_comes_back_with_the_goods(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }
        $order = $this->order();
        WorkOrders::issue($order, 4, '2026-12-10', $this->owner->id);
        WorkOrders::issueExtra($order, $this->steel->id, 2, '2026-12-10', $this->owner->id);
        WorkOrders::complete($order, 2, 0, [], '2026-12-10', null, false, 0, null, $this->owner->id);

        $balance = function (string $code): float {
            $user = auth()->user();
            auth()->logout();
            app(LedgerPoster::class)->drain(limit: 10000);
            $this->actingAs($user);
            $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));

            return round(DB::table('ledger_lines')->where('ledger_account_id', LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id'))->sum('amount_paise') / 100, 2);
        };

        $this->assertSame(14260.0, $balance(Chart::WORK_IN_PROGRESS));

        WorkOrders::returnMaterial($order, $this->steel->id, 2, $this->owner->id);
        WorkOrders::complete($order, 2, 1, [], '2026-12-10', null, true, 0, null, $this->owner->id);
        $this->assertSame(0.0, $balance(Chart::WORK_IN_PROGRESS));
        $this->assertSame(-8000.0, $balance(Chart::OVERHEAD_ABSORBED));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));
    }

    public function test_the_report_shows_work_in_progress_and_the_completions(): void
    {
        $order = $this->order();
        WorkOrders::issue($order, 4, '2026-12-10', $this->owner->id);
        WorkOrders::complete($order, 1, 0, [], '2026-12-10', null, false, 0, null, $this->owner->id);

        $report = new ManufacturingReport('2026-12-01', '2026-12-31');
        $this->assertSame([['MO-0001', 20490.0]], array_map(fn ($row) => [$row['order']->reference(), $row['held']], $report->workInProgress()));
        $this->assertSame([1.0, 6830.0, 2000.0], [(float) $report->costSheet()[0]['good'], $report->costSheet()[0]['materials'], $report->costSheet()[0]['conversion']]);

        $this->get(route('reports.manufacturing'))->assertOk()->assertSee('Work in progress now')->assertSee('MO-0001');
    }

    public function test_the_screens_plan_issue_and_complete_an_order(): void
    {
        Volt::test('work-orders.index')->call('openForm')
            ->set('productId', (string) $this->almirah->id)->set('quantity', '2')->set('dueOn', '2026-12-20')
            ->call('save')->assertHasNoErrors();
        $order = WorkOrder::sole();

        $this->get(route('work-orders.index'))->assertOk()->assertSee('MO-0001')->assertSee('Steel almirah');

        Volt::test('work-orders.show', ['workOrder' => $order])
            ->set('issueUnits', '2')->call('issue')->assertHasNoErrors()
            ->set('made', '2')->set('final', true)->call('complete')->assertHasNoErrors();

        $this->assertSame([WorkOrderStatus::Completed, 2.0], [$order->fresh()->status, (float) $this->almirah->fresh()->stock_quantity]);
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('Completions')->assertSee('Production #'.ProductionRun::sole()->id);
        $this->get('/dashboard')->assertSee(route('work-orders.index'), false);
    }

    public function test_only_a_manufacturer_has_work_orders(): void
    {
        foreach (['bakery' => 404, 'trading_company' => 404, 'agency' => 404] as $category => $status) {
            $shop = Shop::create(['name' => 'Shop '.$category, 'business_category' => $category]);
            $this->actingAs(User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]));
            $this->get('/work-orders')->assertStatus($status);
        }

        $other = Shop::create(['name' => 'Other factory', 'business_category' => 'manufacturer']);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
        $this->get(route('work-orders.show', $this->order()))->assertNotFound();
    }
}
