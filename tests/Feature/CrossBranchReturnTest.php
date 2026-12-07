<?php

namespace Tests\Feature;

use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\SaleReturns;
use App\Actions\StartLedger;
use App\Enums\StockInOrigin;
use App\Enums\StockMovementKind;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Branch;
use App\Models\LedgerLine;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\User;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\StockMovementHealth;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B3 (decision Q7): with stock kept per branch, goods sold at one branch
 * can come back at another, and land in the returning branch's own stock, as a
 * split of the batch they were sold from (same cost and dates). Returned at the
 * same branch, or with one stock for the shop, nothing changes: back into the
 * very batch it was sold from.
 */
class CrossBranchReturnTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected User $owner;

    protected int $main;

    protected Branch $mall;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop(['branch_stock_enabled' => true]);
        $this->owner = auth()->user();
        $this->main = BranchContext::current()->mainBranchIdFor($this->theShop->id);
        $this->mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
    }

    protected function workAt(?int $branchId): void
    {
        BranchContext::current()->select($branchId);
    }

    /** Tea with one batch at Main (10 at 60, stocked 1 Nov, expiring 31 Mar) and 2 at Mall (at 70). */
    protected function stockedTea(): array
    {
        $tea = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $atMain = CreateStockIn::handle([['product_id' => $tea->id, 'quantity' => 10, 'cost_price' => 60, 'selling_price' => 120.0]], null, 'paid', null, '2026-11-01', null, $this->owner->id, $this->main)->first();
        $atMain->update(['expiry_date' => '2027-03-31', 'batch_number' => 'LT-11']);
        $atMall = CreateStockIn::handle([['product_id' => $tea->id, 'quantity' => 2, 'cost_price' => 70, 'selling_price' => 120.0]], null, 'paid', null, '2026-11-25', null, $this->owner->id, $this->mall->id)->first();

        return [$tea->fresh(), $atMain, $atMall];
    }

    protected function sellAtMain(Product $product, mixed $quantity): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $product->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: now()->toDateString(), amountPaid: Sale::query()->count() >= 0 ? 120 * (float) $quantity : 0, attributes: ['branch_id' => $this->main], paymentMethod: 'cash');
    }

    protected function returnAt(?int $branchId, Sale $sale, Product $product, mixed $quantity, string $disposition = 'restock'): SaleReturn
    {
        $this->workAt($branchId);

        return SaleReturns::create(Sale::withoutGlobalScopes()->findOrFail($sale->id), ['p'.$product->id => ['quantity' => (string) $quantity, 'disposition' => $disposition]], 'cash', null, null, $this->owner->id, byOwner: true);
    }

    protected function assertStockHealthy(): void
    {
        $health = new StockMovementHealth($this->theShop->id);
        $this->assertSame([], $health->mismatches()->map(fn ($r) => (array) $r)->all(), 'Movements add up to stock');
        $this->assertSame([], $health->uncovered()->map(fn ($r) => (array) $r)->all(), 'Batches hold the stock');
        $this->assertSame([], $health->branchMismatches()->map(fn ($r) => (array) $r)->all(), 'Each branch matches the log');
    }

    public function test_returned_at_the_branch_that_sold_it_goes_back_into_its_own_batch(): void
    {
        [$tea, $atMain] = $this->stockedTea();
        $sale = $this->sellAtMain($tea, 4);

        $return = $this->returnAt($this->main, $sale, $tea, 3);

        $this->assertSame($this->main, $return->branch_id);
        $this->assertSame([9, 9, 2], [$atMain->fresh()->quantity_remaining, BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id)]);
        $this->assertSame($atMain->id, $return->items->first()->stock_in_id);
        $this->assertSame(0, StockIn::whereIn('origin', StockInOrigin::splitValues())->count());
        $this->assertStockHealthy();
    }

    public function test_returned_at_another_branch_it_joins_that_branchs_stock_as_a_split_of_its_batch(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $sale = $this->sellAtMain($tea, 4);

        $return = $this->returnAt($this->mall->id, $sale, $tea, 3);

        $this->assertSame($this->mall->id, $return->branch_id);
        $split = StockIn::where('origin', StockInOrigin::Returned->value)->sole();
        $this->assertSame(
            [$this->mall->id, $atMain->id, 3, 3, '60.00', '2026-11-01', '2027-03-31', 'LT-11', null],
            [$split->branch_id, $split->parent_stock_in_id, $split->quantity, $split->quantity_remaining, $split->cost_price, $split->stock_date->toDateString(), $split->expiry_date?->toDateString(), $split->batch_number, $split->vendor_id],
        );
        $this->assertSame([6, 6, 5, 11], [$atMain->fresh()->quantity_remaining, BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), $tea->fresh()->stock_quantity], 'Main is not given it back; Mall has it');
        $this->assertSame($split->id, $return->items->first()->stock_in_id);
        $row = StockMovement::where('kind', StockMovementKind::SaleReturn->value)->sole();
        $this->assertSame([$this->mall->id, $split->id, 3], [$row->branch_id, $row->stock_in_id, $row->quantity]);
        $this->assertStockHealthy();

        // It's the older stock at Mall, so it sells first there; and it is no stock-in.
        $this->assertSame($split->id, $tea->fresh()->nextBatchToSell($this->mall->id)->id);
        $this->assertNotContains($split->id, StockIn::query()->received()->pluck('id')->all());
        $this->assertStringContainsString('came back on a return at this branch', $this->refusal(fn () => \App\Actions\CancelStockIn::handle($split, $this->owner->id, 'no')));
        $this->assertStringContainsString('came back on a return at another branch', $this->refusal(fn () => \App\Actions\UpdateStockIn::handle($atMain->fresh(), ['quantity' => 10, 'vendor_id' => null, 'cost_price' => 55, 'selling_price' => 120, 'stock_date' => '2026-11-01', 'note' => null], $this->owner->id)));

        // Cancelling the return takes it out of Mall again.
        SaleReturns::cancel($return->fresh(), $this->owner->id, 'Entered by mistake');
        $this->assertSame([0, 2, 6], [$split->fresh()->quantity_remaining, BranchStock::held($tea, $this->mall->id), BranchStock::held($tea, $this->main)]);
        $this->assertStockHealthy();
    }

    public function test_a_damaged_return_at_another_branch_is_written_off_there(): void
    {
        [$tea, $atMain] = $this->stockedTea();
        $sale = $this->sellAtMain($tea, 4);

        $return = $this->returnAt($this->mall->id, $sale, $tea, 1, 'damaged');

        $split = StockIn::where('origin', StockInOrigin::Returned->value)->sole();
        $writeOff = \App\Models\StockWriteOff::findOrFail($return->items->first()->stock_write_off_id);
        $this->assertSame([$this->mall->id, $split->id], [$writeOff->branch_id, $writeOff->items->first()->stock_in_id]);
        $this->assertSame([0, 2, 6], [$split->fresh()->quantity_remaining, BranchStock::held($tea, $this->mall->id), $atMain->fresh()->quantity_remaining]);
        $this->assertStockHealthy();
    }

    public function test_sold_from_opening_stock_it_joins_the_returning_branchs_opening_stock(): void
    {
        $this->workAt($this->main);
        $tea = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 6, 'details' => ['category' => null]]);
        $sale = $this->sellAtMain($tea, 2);

        $this->returnAt($this->mall->id, $sale, $tea, 2);

        $this->assertSame(2, StockIn::opening()->where('product_id', $tea->id)->where('branch_id', $this->mall->id)->sole()->quantity_remaining);
        $this->assertSame([4, 2, 0], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), StockIn::where('origin', StockInOrigin::Returned->value)->count()]);
        $this->assertStockHealthy();
    }

    public function test_with_one_stock_for_the_shop_it_goes_back_into_its_own_batch_wherever_it_is_returned(): void
    {
        [$tea, $atMain] = $this->stockedTea();
        $this->theShop->update(['branch_stock_enabled' => false]);
        $sale = $this->sellAtMain($tea, 4);

        $return = $this->returnAt($this->mall->id, $sale, $tea, 3);

        $this->assertSame(9, $atMain->fresh()->quantity_remaining, 'Its own batch, as before');
        $this->assertSame($atMain->id, $return->items->first()->stock_in_id);
        $this->assertSame(0, StockIn::whereIn('origin', StockInOrigin::splitValues())->count());
        $this->assertStockHealthy();
    }

    public function test_the_ledger_values_a_cross_branch_return_at_the_returning_branch(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $fresh = $this->theShop->fresh();
        $this->theShop = $fresh->ledger_started_at ? $fresh : StartLedger::handle(tap($fresh)->update(['ledger_enabled' => true]));
        [$tea] = $this->stockedTea();
        $sale = $this->sellAtMain($tea, 4);

        $this->returnAt($this->mall->id, $sale, $tea, 3);
        app(LedgerPoster::class)->drain();

        $inventory = fn (int $branchId) => round(LedgerLine::query()->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->where('ledger_accounts.code', Chart::INVENTORY)->where('ledger_lines.branch_id', $branchId)->sum('amount_paise') / 100, 2);
        $this->assertSame([360.0, 140.0 + 180.0], [$inventory($this->main), $inventory($this->mall->id)]);

        foreach ((new LedgerHealthReport($this->theShop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'], abs($check['unexplained']), "{$check['label']}: ledger {$check['ledger']}, records {$check['records']}");
        }
    }

    public function test_a_cashier_at_another_branch_finds_the_sale_by_its_receipt_and_returns_it_there(): void
    {
        [$tea] = $this->stockedTea();
        $sale = $this->sellAtMain($tea, 4);
        $role = Role::create(['shop_id' => $this->theShop->id, 'name' => 'Cashier', 'permissions' => ['sales', 'sales-returns']]);
        $cashier = User::factory()->staff()->create(['shop_id' => $this->theShop->id, 'role_id' => $role->id, 'branch_id' => $this->mall->id]);
        $this->actingAs($cashier);

        // Main's sale isn't on Mall's history, but its receipt number finds it.
        $this->get(route('sales.history'))->assertOk()->assertDontSee($sale->invoiceNumber())->assertSee('Goods back from a sale at any branch');
        Livewire::test('sales.history')->set('returnInvoice', 'INV-999999')->call('findForReturn')->assertHasErrors('returnInvoice');
        Livewire::test('sales.history')->set('returnInvoice', $sale->invoiceNumber())->call('findForReturn')->assertRedirect(route('sales.return', $sale));

        $this->get(route('sales.return', $sale))->assertOk()->assertSee("Sold at Main. What comes back here goes into Mall's stock", false);
        Livewire::test('sales.return', ['sale' => Sale::findForReturn($sale->id)])
            ->set('quantities.p'.$tea->id, '2')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('sales.history'));

        $this->assertSame(4, BranchStock::held($tea, $this->mall->id));
        $this->assertSame($this->mall->id, SaleReturn::withoutGlobalScopes()->sole()->branch_id);

        // With one stock for the shop, a branch still sees only its own sales.
        $this->theShop->update(['branch_stock_enabled' => false]);
        $this->get(route('sales.return', $sale))->assertNotFound();
        $this->get(route('sales.history'))->assertDontSee('Goods back from a sale at any branch');
    }

    protected function refusal(callable $act): string
    {
        try {
            $act();
        } catch (\Illuminate\Validation\ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected a refusal.');
    }
}
