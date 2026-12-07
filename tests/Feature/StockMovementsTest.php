<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CancelStockIn;
use App\Actions\CancelStockWriteOff;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\CreateStockWriteOff;
use App\Actions\PurchaseReturns;
use App\Actions\SaleReturns;
use App\Actions\UpdateSale;
use App\Actions\UpdateStockIn;
use App\Enums\StockMovementKind;
use App\Enums\WriteOffReason;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vendor;
use App\ReportQueries\StockMovementHealth;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The stock movement log (App\Actions\StockMovements): every place stock
 * changes writes rows, one per batch slice, with the document, its business
 * date and the balance after; cancelling writes reversing rows; the log always
 * adds up to the product's stock; and nothing can change stock without it.
 */
class StockMovementsTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Vendor $vendor;

    protected Product $phone;

    protected function setUp(): void
    {
        parent::setUp();

        // Midday UTC: the shop's day (Karachi) and the server's day agree.
        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Phone Point', 'business_category' => 'mobile_electronics']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        $this->vendor = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Haris Traders']);
        $this->phone = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Charger', 'price' => 1000, 'cost_price' => 600, 'stock_quantity' => 0, 'details' => ['category' => null]]);
    }

    protected function receive(int $quantity, float $cost, string $date = '2026-11-01'): StockIn
    {
        return CreateStockIn::handle([['product_id' => $this->phone->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 1000]], $this->vendor->id, 'paid', null, $date, null, $this->owner->id, paymentMethod: 'cash')->sole();
    }

    protected function sell(int $quantity, string $date = '2026-11-10'): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $this->phone->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: $date, amountPaid: $quantity * 1000, paymentMethod: 'cash');
    }

    /** @return list<array{0: string, 1: int|float, 2: ?int, 3: string}> kind, quantity, batch, date of the rows written since $after */
    protected function rowsAfter(int $after = 0): array
    {
        return StockMovement::where('id', '>', $after)->orderBy('id')->get()
            ->map(fn (StockMovement $m) => [$m->kind->value, $m->quantity, $m->stock_in_id, $m->moved_on->toDateString()])->all();
    }

    protected function lastId(): int
    {
        return (int) StockMovement::max('id');
    }

    protected function assertLogAddsUp(): void
    {
        $this->assertSame([], (new StockMovementHealth($this->shop->id))->mismatches()->pluck('name')->all(), 'Stock and its movements disagree.');
    }

    public function test_stock_in_sale_and_their_cancels_log_per_batch_with_business_dates(): void
    {
        $old = $this->receive(2, 500, '2026-11-01');
        $new = $this->receive(3, 550, '2026-11-02');
        $this->assertSame([['stock_in', 2, $old->id, '2026-11-01'], ['stock_in', 3, $new->id, '2026-11-02']], $this->rowsAfter());

        $mark = $this->lastId();
        $sale = $this->sell(4, '2026-11-15');
        // Two batch slices, each its own row, on the sale's date, with its line and cost.
        $this->assertSame([['sale', -2, $old->id, '2026-11-15'], ['sale', -2, $new->id, '2026-11-15']], $this->rowsAfter($mark));
        $rows = StockMovement::where('id', '>', $mark)->orderBy('id')->get();
        $this->assertSame([3, 1], $rows->pluck('balance_after')->all());
        $this->assertSame([$sale->id, $sale->id], $rows->pluck('source_id')->all());
        $this->assertSame($sale->items->pluck('id')->sort()->values()->all(), $rows->pluck('source_line_id')->sort()->values()->all());
        $this->assertSame(['500.00', '550.00'], $rows->pluck('cost_price')->all());
        $this->assertLogAddsUp();

        $mark = $this->lastId();
        CancelSale::handle($sale, $this->owner->id, 'wrong');
        // Reversing rows on the day it was cancelled; the sale's rows stay as they were.
        $this->assertSame([['sale_cancelled', 2, $old->id, '2026-11-20'], ['sale_cancelled', 2, $new->id, '2026-11-20']], $this->rowsAfter($mark));
        $this->assertSame(2, StockMovement::where('kind', 'sale')->count());
        $this->assertLogAddsUp();

        $mark = $this->lastId();
        CancelStockIn::handle($new->fresh(), $this->owner->id, 'typo');
        $this->assertSame([['stock_in_cancelled', -3, $new->id, '2026-11-20']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();
    }

    public function test_edits_reverse_the_old_document_and_log_the_new_one(): void
    {
        $batch = $this->receive(5, 500, '2026-11-01');

        $mark = $this->lastId();
        UpdateStockIn::handle($batch, ['quantity' => 7, 'vendor_id' => $this->vendor->id, 'cost_price' => 500, 'selling_price' => 1000, 'stock_date' => '2026-11-03', 'note' => null], $this->owner->id);
        $this->assertSame([['stock_in_edit', -5, $batch->id, '2026-11-01'], ['stock_in_edit', 7, $batch->id, '2026-11-03']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();

        // A date-only edit moves the history without changing stock.
        $mark = $this->lastId();
        UpdateStockIn::handle($batch->fresh(), ['quantity' => 7, 'vendor_id' => $this->vendor->id, 'cost_price' => 500, 'selling_price' => 1000, 'stock_date' => '2026-11-04', 'note' => null], $this->owner->id);
        $this->assertSame([['stock_in_edit', -7, $batch->id, '2026-11-03'], ['stock_in_edit', 7, $batch->id, '2026-11-04']], $this->rowsAfter($mark));

        $sale = $this->sell(2, '2026-11-10');
        $mark = $this->lastId();
        UpdateSale::handle($sale, [['product_id' => $this->phone->id, 'product_name' => 'Charger', 'product_type' => 'accessory', 'quantity' => 1, 'discount' => 0, 'custom_price' => 2000]], 0, null, $this->owner->id, '2026-11-12');
        $this->assertSame([['sale_edit', 2, $batch->id, '2026-11-10'], ['sale_edit', -1, $batch->id, '2026-11-12']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();
    }

    public function test_returns_write_offs_and_purchase_returns_log_with_their_cancels(): void
    {
        $batch = $this->receive(10, 500);
        $sale = $this->sell(3);

        $mark = $this->lastId();
        $return = SaleReturns::create($sale->fresh(), ['p'.$this->phone->id => ['quantity' => '2', 'disposition' => 'damaged']], 'cash', null, null, $this->owner->id, '2026-11-18', byOwner: true);
        // Back on its batch, then written off from it: two documents, two rows.
        $this->assertSame([['sale_return', 2, $batch->id, '2026-11-18'], ['write_off', -2, $batch->id, '2026-11-18']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();

        $mark = $this->lastId();
        SaleReturns::cancel($return->fresh(), $this->owner->id, 'mistake');
        $this->assertSame([['write_off_cancelled', 2, $batch->id, '2026-11-20'], ['sale_return_cancelled', -2, $batch->id, '2026-11-20']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();

        $mark = $this->lastId();
        $writeOff = CreateStockWriteOff::handle($this->phone, 1, WriteOffReason::Lost, null, $this->owner->id, '2026-11-19');
        CancelStockWriteOff::handle($writeOff, $this->owner->id);
        $this->assertSame([['write_off', -1, $batch->id, '2026-11-19'], ['write_off_cancelled', 1, $batch->id, '2026-11-20']], $this->rowsAfter($mark));

        $mark = $this->lastId();
        $debit = PurchaseReturns::create($this->vendor->id, [$batch->id => 2], 'damaged', null, '2026-11-19', $this->owner->id);
        PurchaseReturns::cancel($debit, $this->owner->id);
        $this->assertSame([['purchase_return', -2, $batch->id, '2026-11-19'], ['purchase_return_cancelled', 2, $batch->id, '2026-11-20']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();
    }

    public function test_production_and_its_recipe_ingredients_log_both_ways(): void
    {
        $batch = $this->receive(10, 500);
        $box = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Gift box', 'price' => 2500, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        \App\Actions\Recipes::save($this->shop->id, \App\Enums\RecipeOwner::Product, $box->id, [['product_id' => $this->phone->id, 'quantity' => 2]]);

        $mark = $this->lastId();
        $run = \App\Actions\ProductionRuns::record($this->shop->id, $box->id, 3, '2026-11-18', null, null, $this->owner->id);
        $made = StockIn::where('production_run_id', $run->id)->sole();
        // The ingredients leave for the run, and what it made comes in on its own batch, on the day it was made.
        $this->assertSame([['recipe_use', -6, $batch->id, '2026-11-18'], ['production', 3, $made->id, '2026-11-18']], $this->rowsAfter($mark));
        $this->assertSame([$run->id, $run->id], StockMovement::where('id', '>', $mark)->pluck('source_id')->all());
        $this->assertLogAddsUp();

        $mark = $this->lastId();
        \App\Actions\ProductionRuns::cancel($run, 'made by mistake', $this->owner->id);
        $this->assertSame([['production_cancelled', -3, $made->id, '2026-11-20'], ['recipe_returned', 6, $batch->id, '2026-11-20']], $this->rowsAfter($mark));
        $this->assertLogAddsUp();
    }

    public function test_a_new_product_with_stock_logs_its_opening_into_its_opening_batch_and_sells_from_it(): void
    {
        $typed = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Cable', 'price' => 300, 'cost_price' => 120, 'stock_quantity' => 5, 'details' => ['category' => null]]);
        $opening = \App\Models\StockIn::where('product_id', $typed->id)->sole();
        $this->assertTrue($opening->isOpening());
        $row = StockMovement::where('product_id', $typed->id)->sole();
        $this->assertSame([StockMovementKind::Opening, 5, 5, '120.00', $opening->id, 5], [$row->kind, $row->quantity, $row->balance_after, $row->cost_price, $row->stock_in_id, $row->branch_balance_after]);

        CreateSale::handle(lines: [['product_id' => $typed->id, 'quantity' => 2, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: '2026-11-20', amountPaid: 600, paymentMethod: 'cash');
        $sold = StockMovement::where('product_id', $typed->id)->where('kind', 'sale')->sole();
        $this->assertSame([-2, $opening->id, 3, 3], [$sold->quantity, $sold->stock_in_id, $sold->balance_after, $sold->branch_balance_after]);
        $this->assertSame(3, $opening->fresh()->quantity_remaining);

        // No stock, no row.
        $empty = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Case', 'price' => 300, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->assertSame(0, StockMovement::where('product_id', $empty->id)->count());
        $this->assertLogAddsUp();
    }

    public function test_the_health_check_names_a_product_whose_stock_moved_without_a_row(): void
    {
        $this->receive(4, 500);
        $this->assertLogAddsUp();

        Product::whereKey($this->phone->id)->update(['stock_quantity' => 9]);
        $mismatch = (new StockMovementHealth($this->shop->id))->mismatches()->sole();
        $this->assertSame(['Charger', 9, 4, 5], [$mismatch->name, $mismatch->stock, $mismatch->logged, $mismatch->difference]);

        $this->artisan('stock:health')->expectsOutputToContain('Charger')->assertExitCode(1);
    }

    public function test_rows_are_never_edited_or_deleted_by_a_cancel(): void
    {
        $batch = $this->receive(3, 500);
        $sale = $this->sell(1);
        $before = StockMovement::orderBy('id')->get()->map->only(['id', 'kind', 'quantity', 'balance_after'])->all();

        CancelSale::handle($sale, $this->owner->id);
        CancelStockIn::handle($batch->fresh(), $this->owner->id);

        $this->assertSame($before, StockMovement::whereIn('id', array_column($before, 'id'))->orderBy('id')->get()->map->only(['id', 'kind', 'quantity', 'balance_after'])->all());
    }

    public function test_nothing_but_the_helper_changes_stock_directly(): void
    {
        $offenders = [];

        foreach ((new Finder)->files()->in([app_path(), resource_path('views')])->name('*.php') as $file) {
            if (str_ends_with(str_replace('\\', '/', $file->getRealPath()), 'app/Actions/StockMovements.php')) {
                continue;
            }

            if (preg_match('/(increment|decrement)\(\s*[\'"]stock_quantity[\'"]/', $file->getContents())) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Change stock through App\Actions\StockMovements, so it is logged.');
    }
}
