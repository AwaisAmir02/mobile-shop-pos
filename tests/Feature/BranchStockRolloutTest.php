<?php

namespace Tests\Feature;

use App\Actions\BranchStockSwitch;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\SaleReturns;
use App\Actions\StartLedger;
use App\Actions\StockTransfers;
use App\Enums\StockInOrigin;
use App\Enums\StockTransferStatus;
use App\Ledger\LedgerPoster;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockTransfer;
use App\Models\User;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\StockMovementHealth;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B4: the rollout. Stock per branch is off for every shop until its
 * owner switches it on in Settings (decision Q8); switching on gathers all
 * the stock at Main on transfers (decision Q4), whatever was recorded before;
 * and a branch's stock or transfer on its way stops it being archived on the
 * Branches screen.
 */
class BranchStockRolloutTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected User $owner;

    protected int $main;

    protected Branch $mall;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop();
        $this->owner = auth()->user();
        $this->main = BranchContext::current()->mainBranchIdFor($this->theShop->id);
        $this->mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
    }

    protected function tea(array $attributes = []): Product
    {
        return Product::create($attributes + ['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 0, 'details' => ['category' => null]]);
    }

    protected function receiveAt(int $branchId, Product $product, mixed $quantity, float $cost, string $date): StockIn
    {
        return CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 120.0]], null, 'paid', null, $date, null, $this->owner->id, $branchId)->first();
    }

    protected function sellAt(int $branchId, Product $product, mixed $quantity): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $product->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: $this->owner->id, saleDate: now()->toDateString(), amountPaid: 0, attributes: ['branch_id' => $branchId], paymentMethod: 'cash');
    }

    protected function refusal(callable $act): string
    {
        try {
            $act();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first();
        }

        $this->fail('Expected a refusal.');
    }

    protected function assertStockHealthy(): void
    {
        $health = new StockMovementHealth($this->theShop->id);
        $this->assertSame([], $health->mismatches()->map(fn ($r) => (array) $r)->all(), 'Movements add up to stock');
        $this->assertSame([], $health->uncovered()->map(fn ($r) => (array) $r)->all(), 'Batches hold the stock');
        $this->assertSame([], $health->branchMismatches()->map(fn ($r) => (array) $r)->all(), 'Each branch matches the log');
    }

    protected function assertLedgerHealthy(): void
    {
        app(LedgerPoster::class)->drain();

        foreach ((new LedgerHealthReport($this->theShop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'], abs($check['unexplained']), "{$check['label']}: ledger {$check['ledger']}, records {$check['records']}");
        }
    }

    // ── 1. Off by default ─────────────────────────────────────────────

    public function test_every_shop_starts_with_one_stock_and_only_its_owner_sees_the_switch_once_it_has_branches(): void
    {
        $this->assertFalse($this->theShop->fresh()->branch_stock_enabled);
        $this->assertFalse(Shop::create(['name' => 'Brand new'])->fresh()->branch_stock_enabled);
        $this->assertFalse(BranchStock::isOn($this->theShop->id));

        $this->get(route('settings.index', ['tab' => 'branch-stock']))->assertOk()->assertSee('Stock per Branch')->assertSee('Off: every branch sells from the whole shop', false);

        // One branch: nothing to switch.
        $this->mall->update(['archived_at' => now()]);
        BranchContext::current()->forget();
        $this->get(route('settings.index'))->assertOk()->assertDontSee('Stock per Branch');
        $this->mall->update(['archived_at' => null]);
        BranchContext::current()->forget();

        // Not for staff, even with every setting screen.
        $role = Role::create(['shop_id' => $this->theShop->id, 'name' => 'Manager', 'permissions' => ['settings-categories', 'users']]);
        $manager = User::factory()->staff()->create(['shop_id' => $this->theShop->id, 'role_id' => $role->id]);
        $this->actingAs($manager)->get(route('settings.index', ['tab' => 'branch-stock']))->assertOk()->assertDontSee('Stock per Branch');
        Livewire::actingAs($manager)->test('settings.branch-stock')->call('turnOn')->assertForbidden();
        $this->assertFalse(BranchStock::isOn($this->theShop->id));
    }

    // ── 2. The cutover ────────────────────────────────────────────────

    public function test_switching_on_gathers_every_branchs_stock_at_main_whatever_was_recorded_before(): void
    {
        Mail::fake();
        // Already started under LEDGER_FORCE_ON.
        $fresh = $this->theShop->fresh();
        $this->theShop = $fresh->ledger_started_at ? $fresh : StartLedger::handle(tap($fresh)->update(['ledger_enabled' => true]));
        $airport = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Airport']);
        BranchContext::current()->forget();

        // A shop that has been trading with one stock: batches received at all three branches...
        $tea = $this->tea();
        $atMain = $this->receiveAt($this->main, $tea, 10, 60, '2026-11-01');
        $atMall = $this->receiveAt($this->mall->id, $tea, 6, 65, '2026-11-10');
        $atAirport = $this->receiveAt($airport->id, $tea, 2, 70, '2026-11-12');
        $atMall->update(['expiry_date' => '2027-02-28', 'batch_number' => 'M-7']);

        // ...opening stock typed on a product while working at Mall...
        BranchContext::current()->select($this->mall->id);
        $sugar = $this->tea(['name' => 'Sugar', 'stock_quantity' => 4]);
        BranchContext::current()->select(null);
        $this->assertSame($this->mall->id, StockIn::opening()->where('product_id', $sugar->id)->sole()->branch_id);

        // ...a sale at Mall that, with one stock, took Main's older batch, and a return of part of it...
        $sale = $this->sellAt($this->mall->id, $tea, 3);
        $this->assertSame(7, $atMain->fresh()->quantity_remaining);
        SaleReturns::create($sale->fresh(), ['p'.$tea->id => ['quantity' => '1']], 'cash', null, null, $this->owner->id, byOwner: true);

        // ...and a branch archived while it still held stock, as it could be before.
        Livewire::test('branches.index')->call('archive', $airport->id);
        $this->assertNotNull($airport->fresh()->archived_at);
        BranchContext::current()->forget();

        $this->get(route('settings.index', ['tab' => 'branch-stock']))->assertOk()
            ->assertSee('All stock starts at Main')->assertSee('Mall: 2 products')->assertSee('Airport (archived): 1 product');

        Livewire::test('settings.branch-stock')->call('turnOn')->assertHasNoErrors()->assertDispatched('toast', type: 'success', message: 'Stock per branch is on. All stock is at Main now, moved on TR-0001, TR-0002.');

        $this->assertTrue(BranchStock::isOn($this->theShop->id));
        $this->assertSame([16, 4, 0, 0, 20], [BranchStock::held($tea, $this->main), BranchStock::held($sugar, $this->main), BranchStock::held($tea, $this->mall->id) + BranchStock::held($sugar, $this->mall->id), BranchStock::held($tea, $airport->id), $tea->fresh()->stock_quantity + $sugar->fresh()->stock_quantity], 'All of it at Main, none lost');

        $transfers = StockTransfer::orderBy('number')->get();
        $this->assertSame(
            [[$this->mall->id, $this->main, StockTransferStatus::Received, BranchStockSwitch::CUTOVER_NOTE], [$airport->id, $this->main, StockTransferStatus::Received, BranchStockSwitch::CUTOVER_NOTE]],
            $transfers->map(fn (StockTransfer $t) => [$t->from_branch_id, $t->to_branch_id, $t->status, $t->note])->all(),
        );

        // Split off its batch at Main with its own cost, dates and batch number; Mall's opening stock joins Main's.
        $split = StockIn::where('parent_stock_in_id', $atMall->id)->sole();
        $this->assertSame([$this->main, StockInOrigin::Transfer, 6, '65.00', '2026-11-10', '2027-02-28', 'M-7'], [$split->branch_id, $split->origin, $split->quantity_remaining, $split->cost_price, $split->stock_date->toDateString(), $split->expiry_date->toDateString(), $split->batch_number]);
        $this->assertSame(4, StockIn::opening()->where('product_id', $sugar->id)->where('branch_id', $this->main)->sole()->quantity_remaining);
        $this->assertSame(0, $atAirport->fresh()->quantity_remaining);

        // Nothing recorded before changed, and the books and the log still agree.
        $this->assertSame([$this->mall->id, 3], [$sale->fresh()->branch_id, (int) $sale->fresh()->items->sum('quantity')]);
        $this->assertStockHealthy();
        $this->assertLedgerHealthy();
        Mail::assertNothingQueued();

        // From now on Mall sells only what it holds: nothing until it's sent some.
        $this->assertStringContainsString('Main has 16', $this->refusal(fn () => $this->sellAt($this->mall->id, $tea, 1)));
        StockTransfers::receive(StockTransfers::send(StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [['product_id' => $tea->id, 'quantity' => 5]], null, $this->owner->id), $this->owner->id), [], null, $this->owner->id);
        $this->sellAt($this->mall->id, $tea, 2);
        $this->assertSame([11, 3], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id)]);
        $this->assertStockHealthy();
        $this->assertLedgerHealthy();
    }

    public function test_a_shop_with_all_its_stock_at_main_just_switches_on(): void
    {
        $tea = $this->tea();
        $this->receiveAt($this->main, $tea, 10, 60, '2026-11-01');

        $this->get(route('settings.index', ['tab' => 'branch-stock']))->assertSee('Send what another branch should hold there afterwards');
        Livewire::test('settings.branch-stock')->call('turnOn')->assertDispatched('toast', type: 'success', message: 'Stock per branch is on. All stock is at Main.');

        $this->assertSame([true, 0, 10], [BranchStock::isOn($this->theShop->id), StockTransfer::count(), BranchStock::held($tea, $this->main)]);
        $this->assertStringContainsString('already on', $this->refusal(fn () => BranchStockSwitch::turnOn($this->theShop->fresh(), $this->owner->id)));
    }

    public function test_it_switches_off_only_with_nothing_on_its_way_and_switching_on_again_gathers_again(): void
    {
        $tea = $this->tea();
        $this->receiveAt($this->main, $tea, 10, 60, '2026-11-01');
        BranchStockSwitch::turnOn($this->theShop, $this->owner->id);
        $transfer = StockTransfers::send(StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [['product_id' => $tea->id, 'quantity' => 4]], null, $this->owner->id), $this->owner->id);

        Livewire::test('settings.branch-stock')->call('turnOff')->assertHasErrors('branchStock')->assertSee('TR-0001 is on its way');
        $this->assertTrue(BranchStock::isOn($this->theShop->id));

        StockTransfers::receive($transfer, [], null, $this->owner->id);
        Livewire::test('settings.branch-stock')->call('turnOff')->assertHasNoErrors()->assertSee('Off: every branch sells');
        $this->assertFalse(BranchStock::isOn($this->theShop->id));

        // One stock again: Mall sells Main's too.
        $this->sellAt($this->mall->id, $tea, 7);
        $this->assertSame(3, $tea->fresh()->stock_quantity);

        BranchStockSwitch::turnOn($this->theShop, $this->owner->id);
        $this->assertSame([3, 0, 1], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), StockTransfer::where('note', BranchStockSwitch::CUTOVER_NOTE)->count()], 'The first time there was nothing to gather');
        $this->assertStockHealthy();
    }

    // ── 3. Archiving a branch, from the Branches screen ───────────────

    public function test_the_branches_screen_refuses_to_archive_a_branch_holding_stock_or_with_a_transfer_on_its_way(): void
    {
        $tea = $this->tea();
        $this->receiveAt($this->main, $tea, 10, 60, '2026-11-01');
        BranchStockSwitch::turnOn($this->theShop, $this->owner->id);
        BranchContext::current()->forget();

        $transfer = StockTransfers::send(StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [['product_id' => $tea->id, 'quantity' => 4]], null, $this->owner->id), $this->owner->id);

        $this->get(route('branches.index'))->assertOk()->assertSee('Archive Mall?');
        Livewire::test('branches.index')->call('archive', $this->mall->id)
            ->assertDispatched('toast', type: 'error', message: 'Receive or cancel TR-0001 before archiving Mall.');
        $this->assertNull($this->mall->fresh()->archived_at);

        StockTransfers::receive($transfer, [], null, $this->owner->id);
        Livewire::test('branches.index')->call('archive', $this->mall->id)
            ->assertDispatched('toast', type: 'error', message: 'Mall still holds stock. Transfer it to another branch before archiving it.');
        $this->assertNull($this->mall->fresh()->archived_at);

        StockTransfers::receive(StockTransfers::send(StockTransfers::draft($this->theShop->id, $this->mall->id, $this->main, [['product_id' => $tea->id, 'quantity' => 4]], null, $this->owner->id), $this->owner->id), [], null, $this->owner->id);
        Livewire::test('branches.index')->call('archive', $this->mall->id)
            ->assertDispatched('toast', type: 'success', message: 'Mall archived. Its history stays as it is.');
        $this->assertNotNull($this->mall->fresh()->archived_at);
    }

    public function test_with_one_stock_a_branch_holding_batches_can_still_be_archived(): void
    {
        $tea = $this->tea();
        $this->receiveAt($this->mall->id, $tea, 3, 60, '2026-11-01');

        Livewire::test('branches.index')->call('archive', $this->mall->id)->assertDispatched('toast', type: 'success');
        $this->assertNotNull($this->mall->fresh()->archived_at);
        $this->assertSame(3, $tea->fresh()->stock_quantity, 'Still the shop\'s, sold anywhere');
    }
}
