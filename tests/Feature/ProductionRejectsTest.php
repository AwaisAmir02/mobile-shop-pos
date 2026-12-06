<?php

namespace Tests\Feature;

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Enums\RecipeOwner;
use App\Enums\RejectReason;
use App\Models\ProductionReject;
use App\ReportQueries\ManufacturingReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Why a factory's units were rejected (Company group P2): reasons on a run
 * that add up to its rejects, rejects still scrapped with their cost on the
 * good units, and the reasons on Production costs.
 */
class ProductionRejectsTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany();
        Recipes::save($this->shop->id, RecipeOwner::Product, $this->almirah->id, [['product_id' => $this->steel->id, 'quantity' => 10]]);
    }

    public function test_reasons_must_add_up_to_the_rejects(): void
    {
        foreach ([
            'rejects' => [['reason' => 'defective', 'quantity' => 1]],
            'rejects.0.reason' => [['reason' => 'bent', 'quantity' => 2]],
            'rejects.0.quantity' => [['reason' => 'damaged', 'quantity' => 0]],
        ] as $key => $rejects) {
            try {
                ProductionRuns::record($this->shop->id, $this->almirah->id, 5, '2026-12-10', null, null, $this->owner->id, 2, $rejects);
                $this->fail("Should refuse with $key");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }

        $run = ProductionRuns::record($this->shop->id, $this->almirah->id, 5, '2026-12-10', null, null, $this->owner->id, 2, [
            ['reason' => 'defective', 'quantity' => 1, 'note' => 'Weld cracked'],
            ['reason' => 'out_of_spec', 'quantity' => 1],
        ]);

        $this->assertSame([[RejectReason::Defective, 1.0, 'Weld cracked'], [RejectReason::OutOfSpec, 1.0, null]], $run->rejects->map(fn (ProductionReject $r) => [$r->reason, (float) $r->quantity, $r->note])->all());
        // Scrapped: 3 good almirahs carry all 15,000 of steel.
        $this->assertSame([3.0, 5000.0], [(float) $this->almirah->fresh()->stock_quantity, (float) $run->batch->cost_price]);
    }

    public function test_production_costs_lists_rejects_by_reason_including_unrecorded_ones(): void
    {
        ProductionRuns::record($this->shop->id, $this->almirah->id, 5, '2026-12-10', null, null, $this->owner->id, 2, [['reason' => 'defective', 'quantity' => 2]]);
        ProductionRuns::record($this->shop->id, $this->almirah->id, 3, '2026-12-10', null, null, $this->owner->id, 1);
        $cancelled = ProductionRuns::record($this->shop->id, $this->almirah->id, 1, '2026-12-10', null, null, $this->owner->id, 0);
        ProductionRuns::cancel($cancelled, null, $this->owner->id);

        $rows = (new ManufacturingReport('2026-12-01', '2026-12-31'))->rejectsByReason();
        $this->assertSame([['Defective', 2.0, 1], ['Not recorded', 1.0, 1]], array_map(fn ($row) => [$row['reason'], (float) $row['quantity'], $row['runs']], $rows));

        $this->get(route('reports.manufacturing'))->assertOk()->assertSee('Why units were rejected')->assertSee('Not recorded');
    }

    public function test_the_production_screen_records_why(): void
    {
        Volt::test('production.index')
            ->set('productId', (string) $this->almirah->id)->set('quantity', '4')->set('rejectedQuantity', '1')->set('rejectReason', 'damaged')
            ->call('record')->assertHasNoErrors();

        $this->assertSame(RejectReason::Damaged, ProductionReject::sole()->reason);
    }
}
