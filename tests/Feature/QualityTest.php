<?php

namespace Tests\Feature;

use App\Actions\InspectionFiles;
use App\Actions\InspectionPlans;
use App\Actions\Inspections;
use App\Actions\ProductionRuns;
use App\Actions\QualityIssues;
use App\Actions\Recipes;
use App\Actions\WorkOrders;
use App\Enums\BusinessGroup;
use App\Enums\CheckKind;
use App\Enums\CompanyTool;
use App\Enums\InspectionStage;
use App\Enums\InspectionStatus;
use App\Enums\QualityIssueStatus;
use App\Enums\RecipeOwner;
use App\Enums\RejectReason;
use App\Models\Inspection;
use App\Models\InspectionCheck;
use App\Models\Plan;
use App\Models\QualityIssue;
use App\ReportQueries\DefectRates;
use App\Support\CompanyPlanRows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Checks when made, the problem log, defect rates, files kept with an
 * inspection, the screens, and the tool kept to its plan row and to
 * manufacturers and importers.
 *
 * A steel almirah takes 10 kg steel and has one check when made: Doors
 * align (pass or fail). Paint has one on arrival: Seal intact.
 */
class QualityTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 10]]);
        InspectionPlans::save($this->almirah, InspectionStage::Final, [['name' => 'Doors align', 'kind' => CheckKind::PassFail->value]]);
        InspectionPlans::save($this->paint, InspectionStage::Incoming, [['name' => 'Seal intact', 'kind' => CheckKind::PassFail->value]]);
    }

    private function check(InspectionStage $stage): InspectionCheck
    {
        return InspectionCheck::where('stage', $stage->value)->sole();
    }

    /** 10 litre of paint held from Stock In, then inspected: $passed passed. */
    private function inspectedPaint(int $passed, ?RejectReason $reason = null): Inspection
    {
        $held = Inspections::hold($this->paint, ['product_id' => $this->paint->id, 'quantity' => 10, 'cost_price' => 1500, 'selling_price' => 0], $this->vendor->id, null, null, '2026-12-09', $this->owner->id);

        return Inspections::post($held, $passed, $reason?->value, [$this->check(InspectionStage::Incoming)->id => 'pass'], null, $this->owner->id);
    }

    private function refusal(callable $act): string
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected a refusal.');
    }

    public function test_a_work_order_records_its_checks_as_it_goes_into_stock(): void
    {
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 3, null, null, null, $this->owner->id);
        WorkOrders::issue($order, 3, '2026-12-10', $this->owner->id);
        $this->get(route('work-orders.show', $order))->assertOk()->assertSee('data-final-checks', false)->assertSee('Doors align');

        Volt::test('work-orders.show', ['workOrder' => $order->fresh()])->set('made', '3')->set('rejected', '1')->call('complete')->assertHasErrors('results.'.$this->check(InspectionStage::Final)->id);
        $this->assertSame(0, $order->runs()->count(), 'Nothing went in without the checks');

        Volt::test('work-orders.show', ['workOrder' => $order->fresh()])->set('made', '3')->set('rejected', '1')
            ->set('finalResults.'.$this->check(InspectionStage::Final)->id, 'fail')->call('complete')->assertHasNoErrors();

        $inspection = Inspection::where('stage', InspectionStage::Final->value)->sole();
        $this->assertSame([3.0, 2.0, 1.0, false], [(float) $inspection->quantity, (float) $inspection->accepted, (float) $inspection->rejected, $inspection->results[0]['passed']]);
        $this->assertEquals(2, $this->almirah->fresh()->stock_quantity, 'A failed check stops nothing');

        ProductionRuns::cancel($order->runs()->sole(), 'Mistake', $this->owner->id);
        $this->assertSame(InspectionStatus::Cancelled, $inspection->fresh()->status);
    }

    public function test_production_records_its_checks_and_products_without_them_are_left_alone(): void
    {
        Volt::test('production.index')->set('productId', (string) $this->almirah->id)->assertSee('Doors align')->set('quantity', '1')
            ->set('finalResults.'.$this->check(InspectionStage::Final)->id, 'pass')->call('record')->assertHasNoErrors();
        $this->assertSame(1, Inspection::where('stage', InspectionStage::Final->value)->count());

        $cabinet = $this->material('Cabinet', 'piece', 0, 'Finished goods');
        Recipes::save($this->shop->id, RecipeOwner::Product, $cabinet->id, [['product_id' => $this->steel->id, 'quantity' => 5]]);
        Volt::test('production.index')->set('productId', (string) $cabinet->id)->assertDontSee('data-final-checks', false)->set('quantity', '1')->call('record')->assertHasNoErrors();
        $this->assertSame(1, Inspection::count());
        $this->assertEquals(1, $cabinet->fresh()->stock_quantity);
    }

    public function test_the_problem_log_and_defect_rates(): void
    {
        $failed = $this->inspectedPaint(8, RejectReason::Damaged);
        $this->inspectedPaint(10);

        $this->assertStringContainsString('Say what went wrong', $this->refusal(fn () => QualityIssues::save($this->shop->id, null, ['foundOn' => '2026-12-10'], $this->owner->id)));
        $issue = QualityIssues::save($this->shop->id, null, ['title' => 'Dented tins', 'foundOn' => '2026-12-10', 'vendorId' => $this->vendor->id, 'inspectionId' => $failed->id], $this->owner->id);
        $this->assertSame(['QP-0001', QualityIssueStatus::Open], [$issue->reference(), $issue->status]);
        $this->assertStringContainsString('Say what was done', $this->refusal(fn () => QualityIssues::close($issue)));
        QualityIssues::save($this->shop->id, $issue, ['title' => 'Dented tins', 'foundOn' => '2026-12-10', 'action' => 'Supplier to pack in cartons'], $this->owner->id);
        QualityIssues::close($issue->fresh());
        $this->assertSame(QualityIssueStatus::Closed, $issue->fresh()->status);

        $report = new DefectRates('2026-12-01', '2026-12-31');
        $this->assertSame([[$this->vendor->name, 2, 20.0, 2.0, 10.0]], array_map(fn (array $row) => [$row['vendor']->name, $row['lots'], (float) $row['received'], (float) $row['rejected'], $row['rate']], $report->bySupplier()));
        $this->assertSame([[RejectReason::Damaged, 1, 0]], array_map(fn (array $row) => [$row['reason'], $row['incoming'], $row['production']], $report->byReason()));
    }

    public function test_files_are_kept_with_an_inspection(): void
    {
        Storage::fake('deliverables');
        $inspection = $this->inspectedPaint(10);

        $file = InspectionFiles::attach($inspection, UploadedFile::fake()->createWithContent('mill certificate.pdf', 'pdf'), $this->owner->id);
        Storage::disk('deliverables')->assertExists($file->path);
        $this->assertStringStartsWith($this->shop->id.'/inspections/', $file->path);
        $this->assertStringContainsString('25 MB', $this->refusal(fn () => InspectionFiles::attach($inspection, UploadedFile::fake()->create('big.mp4', 25 * 1024 + 1), $this->owner->id)));

        InspectionFiles::remove($file);
        $this->assertSame([], Storage::disk('deliverables')->allFiles());
    }

    public function test_the_screens(): void
    {
        $held = Inspections::hold($this->paint, ['product_id' => $this->paint->id, 'quantity' => 10, 'cost_price' => 1500, 'selling_price' => 0], $this->vendor->id, null, null, '2026-12-09', $this->owner->id);
        $done = $this->inspectedPaint(7, RejectReason::Defective);

        $this->get(route('dashboard'))->assertSee(route('quality.index'), false);
        $this->get(route('quality.index'))->assertOk()->assertSee('QC-0001')->assertDontSee('QC-0002');
        $this->get(route('quality.index', ['show' => 'to-return']))->assertOk()->assertSee('QC-0002');
        $this->get(route('quality.inspection', $held))->assertOk()->assertSee('data-post-inspection', false)->assertSee('Seal intact');
        $this->get(route('quality.inspection', $done))->assertOk()->assertSee('data-return-rejected', false)->assertSee('data-log-problem', false);
        $this->get(route('quality.plans'))->assertOk()->assertSee('Steel almirah')->assertSee('When made: 1', false);
        $this->get(route('quality.issues', ['inspection' => $done->id]))->assertOk();
        $this->get(route('quality.rates'))->assertOk()->assertSee($this->vendor->name);
        $this->get(route('products.show', $this->paint))->assertOk()->assertSee('data-awaiting-inspection', false);

        Volt::test('quality.inspection', ['inspection' => $held])->set('answers.'.$this->check(InspectionStage::Incoming)->id, 'pass')->set('accepted', '10')->call('post')->assertHasNoErrors();
        $this->assertEquals(37, $this->paint->fresh()->stock_quantity);
        Volt::test('quality.plans')->set('productId', (string) $this->steel->id)->set('rows.0.name', 'Gauge')->set('rows.0.kind', CheckKind::Measure->value)
            ->set('rows.0.min', '0.9')->set('rows.0.max', '1.1')->set('rows.0.unit', 'mm')->call('save')->assertHasNoErrors();
        $this->assertSame('0.9–1.1 mm', InspectionPlans::checks($this->steel, InspectionStage::Incoming)->sole()->limits());
        Volt::test('quality.issues')->call('openForm')->set('title', 'Paint skin')->call('save')->assertHasNoErrors();
        $this->assertSame(1, QualityIssue::count());
    }

    public function test_it_is_only_for_plans_that_include_it_and_only_for_factories_and_importers(): void
    {
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'Factory', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:quality' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);
        $this->actingAs($this->owner->fresh());

        $this->get(route('quality.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee(route('quality.index'), false);
        $this->assertSame([], InspectionPlans::inspected($this->shop->fresh(), [$this->paint->id], InspectionStage::Incoming), 'Existing checks are ignored once the row is off');
        $order = WorkOrders::create($this->shop->id, $this->almirah->id, 1, null, null, null, $this->owner->id);
        $this->get(route('work-orders.show', $order))->assertOk()->assertDontSee('data-final-checks', false);

        $this->openCompany('trading_company');
        $this->assertTrue($this->shop->usesTool(CompanyTool::Quality));
        $this->assertSame([InspectionStage::Incoming], InspectionPlans::stages($this->shop), 'No checks when made without manufacturing');
        $this->openCompany('agency');
        $this->assertFalse($this->shop->usesTool(CompanyTool::Quality));
        $this->assertContains(CompanyTool::Quality, CompanyPlanRows::TICKED_BY_HAND);
    }

    public function test_the_migration_unticks_it_on_the_company_plans_there_were(): void
    {
        $row = fn (string $group, array $flags) => DB::table('plans')->insertGetId(['business_group' => $group, 'name' => $group.uniqid(), 'price' => 1, 'billing_interval' => 'monthly', 'features' => '[]', 'limits' => '[]', 'feature_flags' => json_encode($flags), 'trial_days' => 0, 'is_active' => 1]);
        $old = $row('company', ['tool:warehouse' => true]);
        $food = $row('food', ['tool:tables' => true]);

        CompanyPlanRows::untick('tool:quality');

        $flags = fn (int $id) => json_decode(DB::table('plans')->where('id', $id)->value('feature_flags'), true);
        $this->assertEquals(['tool:warehouse' => true, 'tool:quality' => false], $flags($old));
        $this->assertSame(['tool:tables' => true], $flags($food));
    }
}
