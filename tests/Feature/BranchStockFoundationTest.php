<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CancelStockIn;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\SaleReturns;
use App\Actions\StartLedger;
use App\Actions\UpdateStockIn;
use App\Enums\StockMovementKind;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerObserver;
use App\Ledger\LedgerPoster;
use App\Models\Branch;
use App\Models\CakeOrder;
use App\Models\LedgerEntry;
use App\Models\LedgerLine;
use App\Models\Product;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\ReportQueries\ExpiryReport;
use App\ReportQueries\PurchaseReport;
use App\ReportQueries\StockInReport;
use App\ReportQueries\StockMovementHealth;
use App\Services\ProductImportService;
use App\Support\BranchContext;
use App\Support\UncoveredStockConversion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B0: every unit of stock sits in a batch at a branch. Nothing sells
 * differently yet: opening stock costs and sells exactly as stock no batch
 * covered always did, the conversion posts nothing to the ledger, and the
 * health check proves batches, the log and each branch agree.
 */
class BranchStockFoundationTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop(['expiry_tracking_enabled' => true]);
    }

    protected function loose(int $stock = 10, float $cost = 40): Product
    {
        return Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => $cost, 'stock_quantity' => $stock, 'details' => ['category' => null]]);
    }

    protected function sell(Product $product, mixed $quantity): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $product->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: auth()->id(), saleDate: now()->toDateString(), amountPaid: 0, paymentMethod: 'cash');
    }

    protected function receive(Product $product, mixed $quantity, float $cost = 60): StockIn
    {
        return CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 120.0]], null, 'paid', null, now()->toDateString(), null, auth()->id())->first();
    }

    /** Stock as it stood before B0: on the product, in no batch, and no row for it. */
    /** Stock as it stood before B0: on the product, in no batch, logged at Main with no branch balance (Round A's go-live row). */
    protected function legacyUncovered(Product $product, mixed $quantity): void
    {
        DB::table('products')->where('id', $product->id)->update(['stock_quantity' => DB::raw('stock_quantity + '.$quantity)]);
        DB::table('stock_movements')->insert([
            'shop_id' => $product->shop_id, 'branch_id' => BranchContext::current()->mainBranchIdFor($product->shop_id), 'product_id' => $product->id,
            'stock_in_id' => null, 'quantity' => $quantity, 'balance_after' => DB::table('products')->where('id', $product->id)->value('stock_quantity'),
            'branch_balance_after' => null, 'cost_price' => $product->cost_price, 'kind' => 'opening', 'source_type' => Product::class, 'source_id' => $product->id,
            'moved_on' => '2026-11-21', 'created_at' => now(),
        ]);
    }

    protected function convert(): void
    {
        DB::statement("SET @go_live = '2026-12-30'");

        foreach (UncoveredStockConversion::STATEMENTS as $sql) {
            DB::statement($sql);
        }
    }

    protected function health(): StockMovementHealth
    {
        return new StockMovementHealth($this->theShop->id);
    }

    protected function assertAllHealthy(): void
    {
        $health = $this->health();
        $this->assertSame([], $health->mismatches()->map(fn ($r) => (array) $r)->all(), 'Movements add up to stock');
        $this->assertSame([], $health->uncovered()->map(fn ($r) => (array) $r)->all(), 'Batches hold the stock');
        $this->assertSame([], $health->branchMismatches()->map(fn ($r) => (array) $r)->all(), 'Each branch matches the log');
    }

    protected function sheet(array $rows): string
    {
        Storage::fake('local');
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Products');
        $sheet->fromArray(['Name', 'Main Category', 'Sub-Category', 'Brand', 'Model', 'IMEI/Serial', 'Selling Price', 'Cost Price', 'Stock Qty'], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');
        $path = Storage::disk('local')->path('b0-'.uniqid().'.xlsx');
        @mkdir(dirname($path), 0777, true);
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    // ── Schema ─────────────────────────────────────────────────────────

    public function test_the_foundation_tables_and_columns_exist(): void
    {
        foreach (['stock_transfers', 'stock_transfer_lines', 'stock_transfer_slices'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        $this->assertTrue(Schema::hasColumns('stock_ins', ['origin', 'parent_stock_in_id', 'stock_transfer_line_id']));
        $this->assertTrue(Schema::hasColumn('stock_movements', 'branch_balance_after'));

        foreach (['sales_orders', 'purchase_returns', 'production_runs', 'work_orders', 'quotations', 'catering_events', 'cake_orders'] as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'branch_id'), $table);
        }
    }

    public function test_the_seven_documents_record_their_branch_but_lists_stay_shop_wide(): void
    {
        $main = Branch::find(BranchContext::current()->mainBranchIdFor($this->theShop->id));
        $mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
        BranchContext::current()->select($mall->id);

        $customer = \App\Models\Customer::create(['shop_id' => $this->theShop->id, 'name' => 'Bilal', 'phone' => '03001234567']);
        $vendor = \App\Models\Vendor::create(['shop_id' => $this->theShop->id, 'name' => 'Acme']);
        $order = SalesOrder::create(['shop_id' => $this->theShop->id, 'customer_id' => $customer->id, 'order_date' => now()->toDateString(), 'status' => 'booked']);
        $cake = CakeOrder::create(['shop_id' => $this->theShop->id, 'customer_id' => $customer->id, 'number' => 1, 'size' => '1 kg', 'flavour' => 'Chocolate', 'pickup_at' => now(), 'price' => 1500, 'status' => 'booked']);
        $return = PurchaseReturn::create(['shop_id' => $this->theShop->id, 'vendor_id' => $vendor->id, 'return_date' => now()->toDateString(), 'reason' => 'Faulty', 'total_value' => 0, 'status' => 'active']);

        $this->assertSame([$mall->id, $mall->id, $mall->id], [$order->branch_id, $cake->branch_id, $return->branch_id]);

        BranchContext::current()->select($main->id);
        $this->assertSame(1, SalesOrder::count(), 'Not filtered by branch until per-branch stock is on');
        $this->assertSame(1, CakeOrder::count());
        $this->assertSame(1, PurchaseReturn::count());
    }

    // ── Opening batches from the three entry points ─────────────────────

    public function test_the_product_form_quick_create_and_import_put_starting_stock_in_an_opening_batch(): void
    {
        Livewire::test('products.index')->set('type', 'grocery')->set('name', 'Form Tea')->set('price', '100')->set('stock_quantity', '6')->call('save')->assertHasNoErrors();
        Livewire::test('products.quick-create')->set('type', 'grocery')->set('name', 'Quick Tea')->set('price', '100')->set('stock_quantity', '4')->call('save')->assertHasNoErrors();
        (new ProductImportService)->commit($this->sheet([['Imported Tea', 'Grocery', '', '', '', '', '100', '40', '9']]), $this->theShop->id);
        Livewire::test('products.index')->set('type', 'grocery')->set('name', 'Empty Tea')->set('price', '100')->set('stock_quantity', '0')->call('save')->assertHasNoErrors();

        foreach (['Form Tea' => 6, 'Quick Tea' => 4, 'Imported Tea' => 9] as $name => $stock) {
            $product = Product::where('name', $name)->sole();
            $batch = StockIn::where('product_id', $product->id)->sole();
            $this->assertTrue($batch->isOpening(), $name);
            $this->assertSame([$stock, $stock, null, null], [$batch->quantity, $batch->quantity_remaining, $batch->cost_price, $batch->selling_price], $name);
            $this->assertNotNull($batch->branch_id, $name);
            $this->assertSame($batch->id, StockMovement::where('product_id', $product->id)->sole()->stock_in_id, $name);
        }

        $this->assertSame(0, StockIn::where('product_id', Product::where('name', 'Empty Tea')->sole()->id)->count(), 'No stock, no batch');
        $this->assertAllHealthy();
    }

    public function test_a_product_added_while_working_in_a_branch_opens_its_stock_there(): void
    {
        $mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
        BranchContext::current()->select($mall->id);

        $product = $this->loose(5);

        $this->assertSame($mall->id, StockIn::where('product_id', $product->id)->sole()->branch_id);
        $this->assertSame([$mall->id, 5], [StockMovement::where('product_id', $product->id)->sole()->branch_id, StockMovement::where('product_id', $product->id)->sole()->branch_balance_after]);
    }

    // ── Opening stock sells exactly as stock no batch covered did ──────

    public function test_opening_stock_sells_after_received_batches_at_the_products_price_and_current_cost(): void
    {
        $product = $this->loose(4, cost: 40);
        $batch = $this->receive($product, 3, 60);
        $product->fresh()->update(['cost_price' => 45]);

        $sale = $this->sell($product->fresh(), 5);
        $items = $sale->items()->orderBy('id')->get();

        $this->assertSame([$batch->id, 3, '60.00', '120.00'], [$items[0]->stock_in_id, $items[0]->quantity, $items[0]->cost_price, $items[0]->unit_price]);
        $this->assertTrue(StockIn::find($items[1]->stock_in_id)->isOpening());
        $this->assertSame([2, '45.00', '100.00'], [$items[1]->quantity, $items[1]->cost_price, $items[1]->unit_price], 'The product\'s current cost and own price, as stock no batch covered had');
        $this->assertAllHealthy();
    }

    public function test_opening_stock_is_not_a_stock_in_a_purchase_or_an_expiry_line_and_cannot_be_edited_there(): void
    {
        $product = $this->loose(5);
        $opening = StockIn::where('product_id', $product->id)->sole();
        $this->receive($product, 2);

        $this->assertSame(1, (new StockInReport)->query()->count());
        $this->assertSame(1, (new PurchaseReport)->query()->count());
        $this->assertSame(0, (new ExpiryReport)->undated()->where('id', $opening->id)->count());
        $this->assertFalse(Shop::create(['name' => 'Salon', 'business_category' => 'salon'])->keepsStock());

        foreach ([fn () => UpdateStockIn::handle($opening, ['quantity' => 3], auth()->id()), fn () => CancelStockIn::handle($opening, auth()->id())] as $attempt) {
            try {
                $attempt();
                $this->fail('Opening stock must be refused here');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('opening stock', implode(' ', $e->validator->errors()->all()));
            }
        }
    }

    // ── Restoring stock sold before every unit had a batch ─────────────

    public function test_a_legacy_sale_from_no_batch_goes_back_to_its_branchs_opening_stock_when_cancelled(): void
    {
        $product = $this->loose(0);
        $this->legacyUncovered($product, 6);
        $sale = $this->sell($product->fresh(), 4);
        $this->assertNull($sale->items()->sole()->stock_in_id, 'Sold with no batch, as before B0');

        CancelSale::handle($sale, auth()->id());

        $opening = StockIn::where('product_id', $product->id)->opening()->sole();
        $this->assertSame([4, $sale->branch_id], [$opening->quantity_remaining, $opening->branch_id]);
        $this->assertSame($opening->id, StockMovement::where('kind', StockMovementKind::SaleCancelled->value)->sole()->stock_in_id);

        $this->convert();   // the 2 still uncovered join the same Main opening batch
        $this->assertSame(6, $opening->fresh()->quantity_remaining);
        $this->assertSame([], $this->health()->uncovered()->all());
    }

    public function test_a_legacy_item_returned_goes_to_opening_stock_and_cancelling_the_return_takes_it_back(): void
    {
        $product = $this->loose(0);
        $this->legacyUncovered($product, 5);
        $sale = $this->sell($product->fresh(), 3);
        $item = $sale->items()->sole();

        $return = SaleReturns::create($sale->fresh(), ['p'.$product->id => ['quantity' => '2']], 'cash', null, 'Changed mind', auth()->id(), byOwner: true, refundTo: SaleReturns::REFUND_CASH);
        $returned = $return->items()->sole();
        $opening = StockIn::where('product_id', $product->id)->opening()->sole();

        $this->assertSame($opening->id, $returned->stock_in_id);
        $this->assertSame(2, $opening->quantity_remaining);

        SaleReturns::cancel($return->fresh(), auth()->id(), 'Mistake');

        $this->assertSame(0, $opening->fresh()->quantity_remaining);
        $this->assertSame(2, $product->fresh()->stock_quantity);
    }

    // ── The conversion ───────────────────────────────────────────────

    public function test_the_conversion_makes_uncovered_stock_an_opening_batch_at_main_once_and_leaves_overcounted_stock_to_health(): void
    {
        $tea = $this->loose(0);
        $this->receive($tea, 3);
        $this->legacyUncovered($tea, 7);
        $over = $this->piece($this->theShop, ['name' => 'Overcounted']);
        $this->receive($over, 5);
        DB::table('products')->where('id', $over->id)->update(['stock_quantity' => 2]);

        $this->assertEqualsCanonicalizing([$tea->id, $over->id], $this->health()->uncovered()->pluck('product_id')->all());

        $this->convert();
        $this->convert();   // safe to run again

        $opening = StockIn::where('product_id', $tea->id)->opening()->sole();
        $main = BranchContext::current()->mainBranchIdFor($this->theShop->id);
        $this->assertSame([7, 7, $main, '2026-12-30', null], [$opening->quantity, $opening->quantity_remaining, $opening->branch_id, $opening->stock_date->toDateString(), $opening->cost_price]);
        $this->assertSame(0, StockIn::where('product_id', $over->id)->opening()->count(), 'Batches already hold more than the stock: left for health');
        $this->assertSame([$over->id], $this->health()->uncovered()->pluck('product_id')->all());

        // More drift later is topped up into the same batch.
        $this->legacyUncovered($tea, 2);
        $this->convert();
        $this->assertSame(9, $opening->fresh()->quantity_remaining);
        $this->assertSame(1, StockIn::where('product_id', $tea->id)->opening()->count());
    }

    public function test_the_conversion_writes_each_branchs_baseline_and_the_log_then_tracks_each_branch(): void
    {
        $main = Branch::find(BranchContext::current()->mainBranchIdFor($this->theShop->id));
        $mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        $tea = $this->loose(0);
        $atMall = $this->receive($tea, 4);
        $atMall->update(['branch_id' => $mall->id]);
        $this->receive($tea, 3);
        $this->legacyUncovered($tea, 2);
        // Before B0 nothing kept a branch's running balance.
        DB::table('stock_movements')->update(['branch_balance_after' => null]);

        $this->convert();

        $baselines = StockMovement::where('kind', StockMovementKind::BranchOpening->value)->orderBy('branch_id')->get();
        $this->assertSame([[$main->id, 0, 5], [$mall->id, 0, 4]], $baselines->map(fn ($m) => [$m->branch_id, $m->quantity, $m->branch_balance_after])->all());
        $this->assertAllHealthy();

        // Selling from the shared pool takes Mall's batch first (oldest); the row is at the branch whose stock moved.
        $this->sell($tea->fresh(), 5);
        $rows = StockMovement::where('kind', 'sale')->orderBy('id')->get();
        $this->assertSame([[$mall->id, -4, 0], [$main->id, -1, 4]], $rows->map(fn ($m) => [$m->branch_id, $m->quantity, $m->branch_balance_after])->all());
        $this->assertAllHealthy();

        $this->convert();   // a second run adds no baseline
        $this->assertSame(2, StockMovement::where('kind', StockMovementKind::BranchOpening->value)->count());
    }

    public function test_health_names_a_branch_whose_batches_moved_outside_the_log(): void
    {
        $tea = $this->loose(5);
        $opening = StockIn::where('product_id', $tea->id)->sole();
        $this->assertAllHealthy();

        // Batch and stock moved together, but behind the log's back.
        $opening->decrement('quantity_remaining', 2);
        DB::table('products')->where('id', $tea->id)->update(['stock_quantity' => 3]);

        $row = $this->health()->branchMismatches()->sole();
        $this->assertSame(['Loose Tea', 5, 3, -2], [$row->name, $row->logged, $row->in_batches, $row->difference]);
        $this->artisan('stock:health')->expectsOutputToContain('Branch stock out of step')->assertExitCode(1);
    }

    // ── The ledger: nothing moves ──────────────────────────────────────

    public function test_converting_uncovered_stock_posts_nothing_and_inventory_keeps_its_value(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $fresh = $this->theShop->fresh();
        if (! $fresh->ledger_started_at) {
            $fresh->forceFill(['ledger_enabled' => true])->save();
        }
        $shop = $fresh->ledger_started_at ? $fresh : StartLedger::handle($fresh);
        $tea = $this->loose(0, cost: 40);
        $this->receive($tea, 3, 60);
        $this->legacyUncovered($tea, 10);
        app(LedgerObserver::class)->saved($tea->fresh());
        $poster = app(LedgerPoster::class);
        $poster->drain();

        $inventory = fn () => (float) LedgerLine::join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')->where('ledger_accounts.code', Chart::INVENTORY)->sum('amount_paise') / 100;
        $this->assertSame(580.0, $inventory());
        $entries = LedgerEntry::count();
        $lines = LedgerLine::count();

        $this->convert();
        app(LedgerObserver::class)->saved($tea->fresh());
        app(LedgerObserver::class)->saved(StockIn::where('product_id', $tea->id)->opening()->sole());
        $poster->drain();

        $this->assertSame([$entries, $lines, 580.0], [LedgerEntry::count(), LedgerLine::count(), $inventory()]);
        $this->assertSame(580.0, \App\Ledger\LedgerOpening::inventoryValue($shop->id));

        // Selling from it still balances exactly as before.
        $this->sell($tea->fresh(), 13);
        $poster->drain();
        $this->assertSame(0.0, $inventory());
        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'));
    }
}
