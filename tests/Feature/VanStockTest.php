<?php

namespace Tests\Feature;

use App\Actions\LoadSheets;
use App\Actions\SalesOrders;
use App\Enums\LoadSheetStatus;
use App\Models\DeliveryRoute;
use App\Models\LoadSheet;
use App\Models\LoadSheetItem;
use App\Models\SalesOrder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\DistributionFixtures;
use Tests\TestCase;

/**
 * A distributor's van stock: what went on the van, product by product, less
 * what was delivered, against what came back when the sheet is settled.
 * Recording the load is optional; once recorded, settling needs the count.
 */
class VanStockTest extends TestCase
{
    use DistributionFixtures, RefreshDatabase;

    protected LoadSheet $sheet;

    protected SalesOrder $first;

    protected SalesOrder $second;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->useShop('distributor');
        $this->stock(100);

        $route = DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Shah Alam Mon', 'visit_days' => ['mon']]);
        $a = $this->customer(['name' => 'Bilal', 'business_name' => null, 'route_id' => $route->id, 'route_sequence' => 1]);
        $b = $this->customer(['name' => 'Hamza', 'business_name' => null, 'route_id' => $route->id, 'route_sequence' => 2]);
        $this->first = SalesOrders::save(null, $a->id, [['product_id' => $this->tea->id, 'quantity' => 12, 'unit_price' => 1400]], null, null, null, $this->owner->id);
        $this->second = SalesOrders::save(null, $b->id, [['product_id' => $this->tea->id, 'quantity' => 5, 'unit_price' => 1400]], null, null, null, $this->owner->id);

        Livewire::test('load-sheets.index')->set('routeId', (string) $route->id)->set('vehicle', 'LES-4512')->call('create')->assertHasNoErrors();
        $this->sheet = LoadSheet::sole();
    }

    public function test_the_load_starts_from_the_loading_list_and_reconciles_on_settling(): void
    {
        $page = Livewire::test('load-sheets.show', ['sheet' => $this->sheet])
            ->call('startLoad')
            ->assertSet('loaded', [$this->tea->id => '17'])
            ->set('loaded.'.$this->tea->id, '20')   // three spare cartons for spot orders
            ->call('saveLoad')
            ->assertHasNoErrors();

        $this->assertSame(20.0, (float) LoadSheetItem::sole()->loaded);

        // Hamza takes 4 of 5; Bilal's order comes back.
        SalesOrders::deliver($this->second->fresh(), [$this->second->lines->first()->id => 4], 0, null, null, $this->owner->id);
        $page->call('bringBack', $this->first->id);

        $row = LoadSheets::vanStock($this->sheet->fresh())[0];
        $this->assertSame([20, 4, 16, null, null], [$row['loaded'], $row['delivered'], $row['on_van'], $row['returned'], $row['difference']]);

        // One short on the count.
        $page = Livewire::test('load-sheets.show', ['sheet' => $this->sheet->fresh()])
            ->assertSet('returned', [$this->tea->id => '16'])
            ->set('returned.'.$this->tea->id, '')
            ->call('settle')
            ->assertHasErrors('returned.'.$this->tea->id)
            ->set('returned.'.$this->tea->id, '15')
            ->call('settle')
            ->assertHasNoErrors()
            ->assertSee('Van stock');

        $this->assertSame(LoadSheetStatus::Settled, $this->sheet->fresh()->status);
        $row = LoadSheets::vanStock($this->sheet->fresh())[0];
        $this->assertSame([15, -1], [$row['returned'], $row['difference']]);

        // A settled van can't be reloaded.
        $this->expectException(ValidationException::class);
        LoadSheets::recordLoad($this->sheet->fresh(), [$this->tea->id => 30]);
    }

    public function test_without_a_recorded_load_settling_works_as_before(): void
    {
        SalesOrders::deliver($this->first->fresh(), [], 0, null, null, $this->owner->id);
        SalesOrders::deliver($this->second->fresh(), [], 0, null, null, $this->owner->id);

        $this->assertSame([], LoadSheets::vanStock($this->sheet));
        Livewire::test('load-sheets.show', ['sheet' => $this->sheet])->call('settle')->assertHasNoErrors();
        $this->assertSame(LoadSheetStatus::Settled, $this->sheet->fresh()->status);
    }

    public function test_a_load_of_nothing_drops_the_product_and_a_bad_count_is_refused(): void
    {
        LoadSheets::recordLoad($this->sheet, [$this->tea->id => 10]);

        try {
            LoadSheets::recordLoad($this->sheet, [$this->tea->id => '-1']);
            $this->fail('A negative load should be refused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('loaded.'.$this->tea->id, $e->errors());
        }

        $this->assertSame(1, LoadSheetItem::count());
        LoadSheets::recordLoad($this->sheet, [$this->tea->id => '0']);
        $this->assertSame(0, LoadSheetItem::count());
    }
}
