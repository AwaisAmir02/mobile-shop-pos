<?php

namespace Tests\Feature;

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\StartLedger;
use App\Enums\RecipeOwner;
use App\Enums\RecordStatus;
use App\Ledger\LedgerPoster;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\StockIn;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\ProductionReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * By-products of a factory's run (App\Support\Byproducts): into stock at
 * their value, which comes off the main product's cost; undone together;
 * the ledger stays healthy. One almirah takes Rs 6,830 of materials.
 */
class ProductionByproductsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected Product $scrap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [
            ['product_id' => $this->steel->id, 'quantity' => 20],
            ['product_id' => $this->paint->id, 'quantity' => 0.5],
            ['product_id' => $this->carton->id, 'quantity' => 1],
        ]);
        $this->scrap = $this->material('Steel scrap', 'kg', 0);
    }

    protected function make(array $byproducts): ProductionRun
    {
        return ProductionRuns::record($this->shop->id, $this->almirah->id, 2, '2026-12-10', null, null, $this->owner->id, 0, [], $byproducts);
    }

    public function test_a_by_product_comes_in_at_its_value_and_lowers_the_main_cost(): void
    {
        $run = $this->make([['product_id' => (string) $this->scrap->id, 'quantity' => '4', 'value' => '50']]);

        $this->assertSame(200.0, (float) $run->byproduct_value);
        $this->assertSame(6730.0, (float) $run->batch->cost_price, '(13,660 less 200) over 2.');
        $scrap = $run->byproducts->sole();
        $this->assertSame([true, 4.0, 50.0], [$scrap->is_byproduct, (float) $scrap->quantity, (float) $scrap->cost_price]);
        $this->assertSame(4.0, (float) $this->scrap->fresh()->stock_quantity);
        $this->assertSame(13460.0, $run->mainCost());

        [$row] = (new ProductionReport('2026-12-01', '2026-12-31'))->rows();
        $this->assertSame(['Steel almirah', 2.0, 13460.0, 2.0], [$row['name'], (float) $row['made'], $row['cost'], (float) $row['onShelf']]);
    }

    public function test_undoing_the_run_takes_its_by_products_out_too_and_not_once_they_are_sold(): void
    {
        $run = $this->make([['product_id' => (string) $this->scrap->id, 'quantity' => '4', 'value' => '50']]);
        ProductionRuns::cancel($run, null, $this->owner->id);

        $this->assertSame(0, StockIn::where('production_run_id', $run->id)->where('status', '!=', RecordStatus::Cancelled->value)->count());
        $this->assertSame(0.0, (float) $this->scrap->fresh()->stock_quantity);
        $this->assertSame(0.0, (float) $this->almirah->fresh()->stock_quantity);

        $second = $this->make([['product_id' => (string) $this->scrap->id, 'quantity' => '4', 'value' => '50']]);
        $second->byproducts->sole()->update(['quantity_remaining' => 3]);
        $this->expectExceptionMessage('sold or written off');
        ProductionRuns::cancel($second, null, $this->owner->id);
    }

    public function test_bad_by_products_are_refused(): void
    {
        foreach ([
            'byproducts.0.product_id' => [['product_id' => (string) $this->almirah->id, 'quantity' => '1', 'value' => '1']],
            'byproducts.0.value' => [['product_id' => (string) $this->scrap->id, 'quantity' => '1', 'value' => '-1']],
            'byproducts' => [['product_id' => (string) $this->scrap->id, 'quantity' => '10', 'value' => '2000']],
        ] as $key => $rows) {
            try {
                $this->make($rows);
                $this->fail("{$key} should be refused.");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $this->assertSame(0, ProductionRun::count(), 'Nothing is recorded when refused.');
    }

    public function test_the_ledger_stays_healthy_with_by_products(): void
    {
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }

        ProductionRuns::setConversionCost($this->almirah, 333.33);
        ProductionRuns::cancel($this->make([['product_id' => (string) $this->scrap->id, 'quantity' => '3', 'value' => '33.33']]), null, $this->owner->id);
        $this->make([['product_id' => (string) $this->scrap->id, 'quantity' => '3.5', 'value' => '41.17']]);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->actingAs($user);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));
    }

    public function test_the_production_screen_records_by_products_for_a_factory(): void
    {
        Volt::test('production.index')
            ->set('productId', (string) $this->almirah->id)->set('quantity', '1')
            ->call('addByproduct')->assertSee('Steel scrap')
            ->set('byproducts.0.product_id', (string) $this->scrap->id)->set('byproducts.0.quantity', '2')->set('byproducts.0.value', '40')
            ->call('record')->assertHasNoErrors()->assertSet('byproducts', [])
            ->assertSee('+ 2 kg Steel scrap');

        $this->assertSame(80.0, (float) ProductionRun::sole()->byproduct_value);

        $this->openCompany('bakery');
        Volt::test('production.index')->assertDontSee('Add a by-product');
    }
}
