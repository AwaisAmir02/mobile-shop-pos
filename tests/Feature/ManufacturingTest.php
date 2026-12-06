<?php

namespace Tests\Feature;

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\StartLedger;
use App\Enums\RecipeOwner;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\FoodIngredientUse;
use App\Models\LedgerAccount;
use App\Models\ProductionRun;
use App\Models\StockIn;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\ManufacturingReport;
use App\ReportQueries\ProductionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * A manufacturer's production (Company group P1): a bill of materials taken
 * from stock, a run refused when materials are short (a bakery's never is),
 * labour and overhead per unit, rejects carried by the good units, the
 * ledger, the cost sheet and material consumption.
 */
class ManufacturingTest extends TestCase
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
    }

    protected function make(int|float $quantity, int|float $rejected = 0): ProductionRun
    {
        return ProductionRuns::record($this->shop->id, $this->almirah->id, $quantity, '2026-12-10', null, null, $this->owner->id, $rejected);
    }

    public function test_a_factory_run_is_refused_when_materials_are_short_and_nothing_is_taken(): void
    {
        // 6 almirahs need 120 kg of steel; there are 100.
        try {
            $this->make(6);
            $this->fail('A factory run should be refused when materials are short.');
        } catch (ValidationException $e) {
            $message = $e->errors()['quantity'][0];
            $this->assertStringContainsString('Steel sheet (needs 120 kg, 100 kg in stock)', $message);
            $this->assertStringNotContainsString('Paint', $message, 'Only what is short is named.');
        }

        $this->assertSame(0, ProductionRun::count());
        $this->assertSame(0, FoodIngredientUse::count());
        $this->assertSame(100.0, (float) $this->steel->fresh()->stock_quantity);
        $this->assertSame(0.0, (float) $this->almirah->fresh()->stock_quantity);
    }

    public function test_a_bakery_is_still_never_stopped(): void
    {
        $this->openCompany('bakery');
        $cake = $this->material('Tea cake', 'piece', 0, 'Bakery');
        $flour = $this->material('Flour', 'kg', 100);
        Recipes::save($this->shop->id, RecipeOwner::Product, $cake->id, [['product_id' => $flour->id, 'quantity' => 0.5]]);

        $this->assertFalse(ProductionRuns::refusesShortage($this->shop));
        $run = ProductionRuns::record($this->shop->id, $cake->id, 10, '2026-12-10', null, null, $this->owner->id);

        $this->assertSame(500.0, (float) $run->shortfall_cost, 'No flour in stock: 5 kg short at Rs 100, recorded, not refused.');
        $this->assertSame(10.0, (float) $cake->fresh()->stock_quantity);
    }

    public function test_a_run_adds_labour_and_overhead_and_the_good_units_carry_the_rejects(): void
    {
        ProductionRuns::setConversionCost($this->almirah, 2000);

        // 4 started, 1 rejected: materials 4 x 6,830 = 27,320; labour and overhead 4 x 2,000 = 8,000.
        $run = $this->make(4, 1);

        $this->assertSame([27320.0, 8000.0, 1.0], [(float) $run->total_cost, (float) $run->conversion_cost, (float) $run->rejected_quantity]);
        $batch = StockIn::where('production_run_id', $run->id)->sole();
        $this->assertSame(3.0, (float) $batch->quantity, 'Only the good ones go into stock.');
        $this->assertSame(11773.33, (float) $batch->cost_price, '35,320 over 3 good units.');
        $this->assertSame(3.0, (float) $this->almirah->fresh()->stock_quantity);
        $this->assertSame([20.0, 18.0, 46.0], [(float) $this->steel->fresh()->stock_quantity, (float) $this->paint->fresh()->stock_quantity, (float) $this->carton->fresh()->stock_quantity]);
    }

    public function test_rejects_must_be_fewer_than_what_was_made_and_the_rate_cant_be_negative(): void
    {
        foreach ([4, 5, -1] as $rejected) {
            try {
                $this->make(4, $rejected);
                $this->fail("$rejected rejects should be refused.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('rejectedQuantity', $e->errors());
            }
        }

        $this->expectException(ValidationException::class);
        ProductionRuns::setConversionCost($this->almirah, -5);
    }

    public function test_undoing_a_run_puts_the_materials_back_and_takes_only_the_good_units_out(): void
    {
        $run = $this->make(2, 1);
        ProductionRuns::cancel($run, null, $this->owner->id);

        $this->assertSame(100.0, (float) $this->steel->fresh()->stock_quantity);
        $this->assertSame(50.0, (float) $this->carton->fresh()->stock_quantity);
        $this->assertSame(0.0, (float) $this->almirah->fresh()->stock_quantity);
    }

    public function test_the_ledger_absorbs_labour_and_overhead_into_inventory_and_stays_healthy(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }
        ProductionRuns::setConversionCost($this->almirah, 2000);
        ProductionRuns::cancel($this->make(1), null, $this->owner->id);
        $this->make(4, 1);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));

        $balance = fn (string $code) => round(DB::table('ledger_lines')->where('ledger_account_id', LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id'))->sum('amount_paise') / 100, 2);
        $this->assertSame(-8000.0, $balance(Chart::OVERHEAD_ABSORBED));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));
    }

    public function test_the_cost_sheet_and_material_consumption(): void
    {
        ProductionRuns::setConversionCost($this->almirah, 2000);
        ProductionRuns::cancel($this->make(1), null, $this->owner->id);
        $this->make(4, 1);
        $this->make(1);

        $report = new ManufacturingReport('2026-12-01', '2026-12-31');
        [$row] = $report->costSheet();
        $this->assertSame(['Steel almirah', 2, 5.0, 1.0, 4.0, 80.0, 34150.0, 10000.0, 44150.0, 11037.5], [$row['name'], $row['runs'], (float) $row['started'], (float) $row['rejected'], (float) $row['good'], $row['yield'], $row['materials'], $row['conversion'], $row['total'], $row['unitCost']]);

        $used = collect($report->consumption())->keyBy('name');
        $this->assertSame([100.0, 30000.0], [(float) $used['Steel sheet']['quantity'], $used['Steel sheet']['cost']]);
        $this->assertSame([5.0, 400.0], [(float) $used['Carton']['quantity'], $used['Carton']['cost']]);
        $this->assertSame(['runs' => 2, 'materials' => 34150.0, 'conversion' => 10000.0, 'total' => 44150.0], $report->totals());

        // The production yield report counts what went into stock, at its full cost.
        [$yield] = (new ProductionReport('2026-12-01', '2026-12-31'))->rows();
        $this->assertSame([4.0, 44150.0], [(float) $yield['made'], $yield['cost']]);
    }

    public function test_the_production_screen_takes_rejects_and_labour_for_a_factory_only(): void
    {
        Volt::test('production.index')
            ->assertSee('Bills of materials')
            ->assertSee('Rejected')
            ->call('editRecipe', $this->almirah->id)
            ->set('conversionCost', '1500')
            ->call('saveRecipe')
            ->assertHasNoErrors()
            ->set('productId', (string) $this->almirah->id)
            ->set('quantity', '6')
            ->call('record')
            ->assertHasErrors('quantity')
            ->set('quantity', '2')
            ->set('rejectedQuantity', '1')
            ->call('record')
            ->assertHasNoErrors();

        $this->assertSame(1500.0, (float) $this->almirah->fresh()->conversion_cost);
        $this->assertSame([2.0, 1.0, 3000.0], [(float) ProductionRun::sole()->quantity, (float) ProductionRun::sole()->rejected_quantity, (float) ProductionRun::sole()->conversion_cost]);

        $this->get('/reports/manufacturing')->assertOk()->assertSee('Production Costs')->assertSee('Steel almirah');

        $this->openCompany('bakery');
        Volt::test('production.index')->assertSee('Recipes')->assertDontSee('Labour & overhead')->assertDontSee('Rejected');
        $this->get('/reports/manufacturing')->assertNotFound();
    }
}
