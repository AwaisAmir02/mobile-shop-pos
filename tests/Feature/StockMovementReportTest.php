<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Enums\StockMovementKind;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\User;
use App\ReportQueries\StockMovementHealth;
use App\ReportQueries\StockMovementReport;
use App\Support\StockMovementBackfill;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * The Stock Movements report (reports.stock-movements) and going live: the
 * opening rows the backfill writes for stock already on hand, and "Not
 * available" for any date before tracking started.
 */
class StockMovementReportTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Product $rice;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Karim Store', 'business_category' => 'kiryana']);
        $this->shop->forceFill(['stock_tracked_from' => '2026-11-05'])->save();
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        $this->rice = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Rice 5kg', 'price' => 1500, 'stock_quantity' => 0, 'details' => ['category' => null]]);
    }

    protected function receive(int $quantity, string $date): StockIn
    {
        return CreateStockIn::handle([['product_id' => $this->rice->id, 'quantity' => $quantity, 'cost_price' => 1200, 'selling_price' => 1500]], null, 'paid', null, $date, null, $this->owner->id)->sole();
    }

    protected function sell(int $quantity, string $date): void
    {
        CreateSale::handle(lines: [['product_id' => $this->rice->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: $date, amountPaid: $quantity * 1500, paymentMethod: 'cash');
    }

    public function test_one_products_stock_at_the_start_and_end_of_a_period(): void
    {
        $this->receive(10, '2026-11-06');
        $this->sell(3, '2026-11-10');
        $this->receive(5, '2026-11-12');
        $this->sell(4, '2026-11-15');

        $report = new StockMovementReport($this->shop, (string) $this->rice->id, '2026-11-11', '2026-11-30');
        $this->assertSame(['opening' => 7, 'moved' => 1, 'closing' => 8, 'in' => 5, 'out' => -4], $report->productSummary());
        $this->assertFalse($report->startsBeforeTracking());
        $this->assertSame(['sale', 'stock_in'], $report->movements()->map(fn ($m) => $m->kind->value)->all());

        // A backdated sale counts on its own day, not the day it was entered.
        $this->sell(1, '2026-11-08');
        $this->assertSame(6, (new StockMovementReport($this->shop, (string) $this->rice->id, '2026-11-11', '2026-11-30'))->productSummary()['opening']);

        $this->assertSame(1, (new StockMovementReport($this->shop, '', '', '', StockMovementKind::StockIn))->movements()->where('moved_on', Carbon::parse('2026-11-12'))->count());
    }

    public function test_before_tracking_started_the_stock_is_not_available(): void
    {
        $this->receive(10, '2026-11-06');

        $report = new StockMovementReport($this->shop, (string) $this->rice->id, '2026-11-01', '2026-11-30');
        $this->assertTrue($report->startsBeforeTracking());
        $this->assertNull($report->productSummary()['opening']);
        $this->assertNull($report->productSummary()['closing']);

        Volt::test('reports.stock-movements')
            ->set('productId', (string) $this->rice->id)->set('from', '2026-11-01')->set('to', '2026-11-30')
            ->assertSee('Not available: tracking started on 05 Nov 2026')
            ->set('from', '2026-11-06')
            ->assertDontSee('Not available: tracking started')
            ->assertSee('Rs 1,200.00');
    }

    public function test_the_go_live_backfill_writes_one_opening_row_per_batch_and_one_for_uncovered_stock(): void
    {
        $a = $this->receive(4, '2026-10-01');
        $b = $this->receive(6, '2026-10-02');
        $spent = $this->receive(2, '2026-10-03');
        // As it stood before the log: stock typed on the product beyond its batches, a batch sold out.
        Product::whereKey($this->rice->id)->update(['stock_quantity' => 13]);
        StockIn::whereKey($spent->id)->update(['quantity_remaining' => 0]);
        $legacy = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Sugar', 'price' => 160, 'cost_price' => 140, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        Product::whereKey($legacy->id)->update(['stock_quantity' => 7]);
        DB::table('stock_movements')->delete();

        DB::statement("SET @go_live = '2026-11-21'");
        DB::statement(StockMovementBackfill::OPENING_SQL);
        DB::statement(StockMovementBackfill::OPENING_SQL);   // safe to run twice

        $rice = StockMovement::where('product_id', $this->rice->id)->orderBy('id')->get();
        $this->assertSame([[null, 3, 3], [$a->id, 4, 7], [$b->id, 6, 13]], $rice->map(fn ($m) => [$m->stock_in_id, $m->quantity, $m->balance_after])->all());
        $this->assertSame(['opening'], $rice->pluck('kind')->map->value->unique()->values()->all());
        $this->assertSame('2026-11-21', $rice->first()->moved_on->toDateString());
        $this->assertSame(['1200.00', '1200.00'], $rice->skip(1)->pluck('cost_price')->values()->all());

        $sugar = StockMovement::where('product_id', $legacy->id)->sole();
        $this->assertSame([7, '140.00', 'App\Models\Product'], [$sugar->quantity, $sugar->cost_price, $sugar->source_type]);
        // The log adds up; the stock no batch covers is Round B's conversion to make (BranchStockFoundationTest).
        $this->assertTrue((new StockMovementHealth($this->shop->id))->mismatches()->isEmpty());
    }

    public function test_the_screen_filters_exports_and_is_on_the_hub_for_shops_that_keep_stock(): void
    {
        $this->receive(10, now()->toDateString());

        $this->get(route('reports.index'))->assertSee('data-report-card="reports.stock-movements"', false);
        $this->get(route('reports.stock-movements'))->assertOk()->assertSee('Stock Movements')->assertSee('Rice 5kg');
        Volt::test('reports.stock-movements')
            ->set('kind', 'sale')->assertSee('No stock movements in this period')
            ->set('kind', '')->call('exportExcel')->assertFileDownloaded()->call('exportPdf')->assertFileDownloaded();

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['reports', 'sales']]);
        $counter = User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);
        $this->actingAs($counter)->get(route('reports.stock-movements'))->assertForbidden();

        $salon = User::factory()->create(['shop_id' => Shop::create(['name' => 'Glow', 'business_category' => 'salon'])->id, 'is_owner' => true]);
        $this->actingAs($salon)->get(route('reports.index'))->assertDontSee('data-report-card="reports.stock-movements"', false);
    }
}
