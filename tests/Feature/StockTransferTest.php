<?php

namespace Tests\Feature;

use App\Actions\CancelStockIn;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\StartLedger;
use App\Actions\StockTransfers;
use App\Actions\UpdateStockIn;
use App\Enums\StockInOrigin;
use App\Enums\StockMovementKind;
use App\Enums\StockTransferStatus;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Branch;
use App\Models\LedgerLine;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\User;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\StockMovementHealth;
use App\Services\StockTransferPdfService;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B2: stock transfers between branches. Draft moves nothing; sending
 * takes stock out of the sending branch's own batches by FIFO, and on its way
 * it is sellable at neither; receiving splits those batches at the receiving
 * branch keeping their dates (decision Q5); cancelling before receipt puts it
 * back in the very batches it left. The ledger holds it in Stock in transit
 * (decision Q6), and the stock-transfers permission gates the screens.
 */
class StockTransferTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected int $main;

    protected Branch $mall;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop(['branch_stock_enabled' => true]);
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
        return CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 120.0]], null, 'paid', null, $date, null, auth()->id(), $branchId)->first();
    }

    /** Tea at Main: 10 stocked on 1 Nov at 60, 5 on 20 Nov at 65; and 3 at Mall on 25 Nov at 70. */
    protected function stockedTea(): array
    {
        $tea = $this->tea();
        $older = $this->receiveAt($this->main, $tea, 10, 60, '2026-11-01');
        $newer = $this->receiveAt($this->main, $tea, 5, 65, '2026-11-20');
        $atMall = $this->receiveAt($this->mall->id, $tea, 3, 70, '2026-11-25');

        return [$tea->fresh(), $older, $newer, $atMall];
    }

    protected function draft(Product $product, mixed $quantity, ?int $from = null, ?int $to = null): StockTransfer
    {
        return StockTransfers::draft($this->theShop->id, $from ?? $this->main, $to ?? $this->mall->id, [['product_id' => $product->id, 'quantity' => $quantity]], null, auth()->id());
    }

    protected function sellAt(int $branchId, Product $product, mixed $quantity): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $product->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: auth()->id(), saleDate: now()->toDateString(), amountPaid: 0, attributes: ['branch_id' => $branchId], paymentMethod: 'cash');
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

    protected function staff(array $permissions, ?int $branchId = null): User
    {
        $role = Role::create(['shop_id' => $this->theShop->id, 'name' => 'Staff '.implode(',', $permissions), 'permissions' => $permissions]);

        return User::factory()->staff()->create(['shop_id' => $this->theShop->id, 'role_id' => $role->id, 'branch_id' => $branchId]);
    }

    // ── Draft ─────────────────────────────────────────────────────────

    public function test_a_draft_moves_nothing_and_is_checked_against_the_sending_branch(): void
    {
        [$tea, $older] = $this->stockedTea();

        $draft = StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [
            ['product_id' => $tea->id, 'quantity' => 4],
            ['product_id' => $tea->id, 'quantity' => 2],
        ], 'For the weekend', auth()->id());

        $this->assertSame(StockTransferStatus::Draft, $draft->status);
        $this->assertSame('TR-0001', $draft->reference());
        $this->assertSame([6], $draft->lines->pluck('quantity')->all(), 'The same product twice is one line');
        $this->assertSame([18, 10, 15], [$tea->fresh()->stock_quantity, $older->fresh()->quantity_remaining, BranchStock::held($tea, $this->main)]);
        $this->assertSame(0, StockMovement::where('kind', StockMovementKind::TransferOut->value)->count());

        // Mall has 3, so it can't send 4; the message says where the rest is.
        $this->assertSame('Only 3 of Loose Tea at Mall. Main has 15.', $this->refusal(fn () => $this->draft($tea, 4, $this->mall->id, $this->main)));
        $this->assertSame('Send it to a different branch from the one it leaves.', $this->refusal(fn () => $this->draft($tea, 1, $this->main, $this->main)));

        // A draft can be changed; the next one gets the next number.
        $changed = StockTransfers::draft($this->theShop->id, $this->main, $this->mall->id, [['product_id' => $tea->id, 'quantity' => 1]], null, auth()->id(), $draft);
        $this->assertSame([$draft->id, [1]], [$changed->id, $changed->lines->pluck('quantity')->all()]);
        $this->assertSame('TR-0002', $this->draft($tea, 1)->reference());
    }

    // ── Sending ───────────────────────────────────────────────────────

    public function test_sending_takes_the_oldest_batches_of_the_sending_branch_and_nothing_sells_on_the_way(): void
    {
        [$tea, $older, $newer, $atMall] = $this->stockedTea();

        $transfer = StockTransfers::send($this->draft($tea, 12), auth()->id());

        $this->assertSame(StockTransferStatus::Sent, $transfer->status);
        $this->assertSame([[$older->id, 10, '60.00'], [$newer->id, 2, '65.00']], $transfer->lines->first()->slices->map(fn ($s) => [$s->stock_in_id, $s->quantity, $s->cost_price])->all());
        $this->assertSame([0, 3, 3], [$older->fresh()->quantity_remaining, $newer->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining], 'Only Main\'s batches, oldest first');
        $this->assertSame(730.0, $transfer->value());

        // On its way it is in neither branch, and out of the shop's sellable total.
        $this->assertSame([3, 3, 6], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), $tea->fresh()->stock_quantity]);
        $this->assertSame('Only 3 of Loose Tea at Main. Mall has 3.', $this->refusal(fn () => $this->sellAt($this->main, $tea->fresh(), 4)));
        $this->assertSame('Only 3 of Loose Tea at Mall. Main has 3.', $this->refusal(fn () => $this->sellAt($this->mall->id, $tea->fresh(), 4)));

        $rows = StockMovement::where('kind', StockMovementKind::TransferOut->value)->orderBy('id')->get();
        $this->assertSame([[-10, $this->main, $older->id], [-2, $this->main, $newer->id]], $rows->map(fn ($r) => [$r->quantity, $r->branch_id, $r->stock_in_id])->all());
        $this->assertStockHealthy();

        $this->assertSame('This transfer was already on its way.', $this->refusal(fn () => StockTransfers::send($transfer, auth()->id())));
    }

    // ── Receiving ─────────────────────────────────────────────────────

    public function test_receiving_splits_each_batch_at_the_receiving_branch_keeping_its_dates_and_cost(): void
    {
        [$tea, $older, $newer, $atMall] = $this->stockedTea();
        $older->update(['expiry_date' => '2027-03-31', 'batch_number' => 'LT-11']);

        $transfer = StockTransfers::send($this->draft($tea, 12), auth()->id());
        $this->assertSame('Send this transfer before receiving it.', $this->refusal(fn () => StockTransfers::receive($this->draft($tea, 1), [], null, auth()->id())));
        $transfer = StockTransfers::receive($transfer, [], null, auth()->id());

        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $children = StockIn::where('origin', StockInOrigin::Transfer->value)->orderBy('id')->get();
        $this->assertSame([
            [$this->mall->id, $older->id, 10, 10, '60.00', '120.00', '2026-11-01', '2027-03-31', 'LT-11', null, '600.00'],
            [$this->mall->id, $newer->id, 2, 2, '65.00', '120.00', '2026-11-20', null, null, null, '130.00'],
        ], $children->map(fn ($c) => [$c->branch_id, $c->parent_stock_in_id, $c->quantity, $c->quantity_remaining, $c->cost_price, $c->selling_price, $c->stock_date->toDateString(), $c->expiry_date?->toDateString(), $c->batch_number, $c->vendor_id, $c->total_cost])->all());
        $this->assertSame($children->pluck('id')->all(), $transfer->lines->first()->slices->pluck('received_stock_in_id')->all());

        $this->assertSame([3, 15, 18], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), $tea->fresh()->stock_quantity]);
        $this->assertSame([[10, $children[0]->id], [2, $children[1]->id]], StockMovement::where('kind', StockMovementKind::TransferIn->value)->orderBy('id')->get()->map(fn ($r) => [$r->quantity, $r->stock_in_id])->all());
        $this->assertTrue(StockMovement::where('kind', StockMovementKind::TransferIn->value)->get()->every(fn ($r) => $r->branch_id === $this->mall->id));
        $this->assertStockHealthy();

        // Transferred stock is the older stock, so Mall sells it before its own newer batch.
        $sale = $this->sellAt($this->mall->id, $tea->fresh(), 11);
        $this->assertSame([[$children[0]->id, 10, '60.00'], [$children[1]->id, 1, '65.00']], $sale->items->map(fn ($i) => [$i->stock_in_id, $i->quantity, $i->cost_price])->all());
        $this->assertSame(3, $atMall->fresh()->quantity_remaining);

        // Never a purchase: not in the stock-in lists, nothing owed to anyone.
        $this->assertSame([$older->id, $newer->id, $atMall->id], StockIn::query()->received()->where('product_id', $tea->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame(5, StockIn::query()->costed()->where('product_id', $tea->id)->count());
        $this->assertSame('This transfer is already received.', $this->refusal(fn () => StockTransfers::receive($transfer, [], null, auth()->id())));
    }

    public function test_stock_from_opening_stock_arrives_in_the_receiving_branchs_opening_stock(): void
    {
        BranchContext::current()->select($this->main);
        $tea = $this->tea(['stock_quantity' => 8]);
        $mainOpening = StockIn::opening()->where('product_id', $tea->id)->sole();
        $this->assertSame($this->main, $mainOpening->branch_id);

        StockTransfers::receive(StockTransfers::send($this->draft($tea, 5), auth()->id()), [], null, auth()->id());

        $mallOpening = StockIn::opening()->where('product_id', $tea->id)->where('branch_id', $this->mall->id)->sole();
        $this->assertSame([3, 5, 0], [$mainOpening->fresh()->quantity_remaining, $mallOpening->quantity_remaining, StockIn::where('origin', StockInOrigin::Transfer->value)->count()]);
        $this->assertSame(8, $tea->fresh()->stock_quantity);
        $this->assertStockHealthy();
    }

    public function test_a_short_receipt_needs_a_reason_and_only_what_arrived_joins_the_branch(): void
    {
        [$tea, $older] = $this->stockedTea();
        $transfer = StockTransfers::send($this->draft($tea, 12), auth()->id());
        $line = $transfer->lines->first();

        $this->assertSame('Only 12 of Loose Tea was sent.', $this->refusal(fn () => StockTransfers::receive($transfer, [$line->id => 13], 'x', auth()->id())));
        $this->assertSame('Some of it didn\'t arrive. Say what happened, so the shortage can be written off.', $this->refusal(fn () => StockTransfers::receive($transfer, [$line->id => 11], '', auth()->id())));

        $transfer = StockTransfers::receive($transfer, [$line->id => 11], 'One packet torn', auth()->id());
        $line = $transfer->lines->first();

        $this->assertSame([11, 1, 'Short 1: One packet torn'], [$line->quantity_received, $line->shortQuantity(), $line->note]);
        $this->assertSame([[10, 10], [2, 1]], $line->slices->map(fn ($s) => [$s->quantity, $s->quantity_received])->all(), 'The shortage comes off the last batch');
        $this->assertSame([3, 14, 17], [BranchStock::held($tea, $this->main), BranchStock::held($tea, $this->mall->id), $tea->fresh()->stock_quantity]);
        $this->assertStockHealthy();
    }

    // ── Cancelling ────────────────────────────────────────────────────

    public function test_a_draft_is_cancelled_with_nothing_to_give_back(): void
    {
        [$tea] = $this->stockedTea();

        $transfer = StockTransfers::cancel($this->draft($tea, 4), null, auth()->id());

        $this->assertSame(StockTransferStatus::Cancelled, $transfer->status);
        $this->assertSame([18, 0], [$tea->fresh()->stock_quantity, StockMovement::whereIn('kind', [StockMovementKind::TransferOut->value, StockMovementKind::TransferCancelled->value])->count()]);
        $this->assertSame('This transfer is already cancelled.', $this->refusal(fn () => StockTransfers::cancel($transfer, 'again', auth()->id())));
        $this->assertSame('This transfer was already cancelled.', $this->refusal(fn () => StockTransfers::send($transfer, auth()->id())));
    }

    public function test_a_sent_transfer_cancelled_goes_back_into_the_very_batches_it_left(): void
    {
        [$tea, $older, $newer, $atMall] = $this->stockedTea();
        $transfer = StockTransfers::send($this->draft($tea, 12), auth()->id());

        $this->assertSame('Say why it\'s being cancelled. Its stock goes back to Main.', $this->refusal(fn () => StockTransfers::cancel($transfer, '', auth()->id())));
        $transfer = StockTransfers::cancel($transfer, 'Van broke down', auth()->id());

        $this->assertSame([10, 5, 3], [$older->fresh()->quantity_remaining, $newer->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
        $this->assertSame(['2026-11-01', '2026-11-20'], [$older->fresh()->stock_date->toDateString(), $newer->fresh()->stock_date->toDateString()], 'Back in its own batches, not a new one dated today');
        $this->assertSame([15, 18, 0], [BranchStock::held($tea, $this->main), $tea->fresh()->stock_quantity, StockIn::where('origin', StockInOrigin::Transfer->value)->count()]);
        $this->assertSame([[10, $older->id], [2, $newer->id]], StockMovement::where('kind', StockMovementKind::TransferCancelled->value)->orderBy('id')->get()->map(fn ($r) => [$r->quantity, $r->stock_in_id])->all());
        $this->assertSame('Van broke down', $transfer->cancel_reason);
        $this->assertStockHealthy();
    }

    public function test_a_received_transfer_cannot_be_cancelled(): void
    {
        [$tea] = $this->stockedTea();
        $transfer = StockTransfers::receive(StockTransfers::send($this->draft($tea, 2), auth()->id()), [], null, auth()->id());

        $this->assertSame('This transfer has been received, so it can\'t be cancelled. To move the stock back, send it back on a new transfer.', $this->refusal(fn () => StockTransfers::cancel($transfer, 'oops', auth()->id())));
        $this->assertSame(StockTransferStatus::Received, $transfer->fresh()->status);
    }

    // ── The ledger ────────────────────────────────────────────────────

    /** @return array<string, float> code => net rupees, debit positive; branch-split when $byBranch */
    protected function balances(bool $byBranch = false): array
    {
        app(LedgerPoster::class)->drain();

        return LedgerLine::query()
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->groupBy('ledger_accounts.code', 'ledger_lines.branch_id')
            ->selectRaw('ledger_accounts.code, ledger_lines.branch_id, SUM(amount_paise) as paise')
            ->toBase()
            ->get()
            ->groupBy(fn ($row) => $byBranch ? $row->code.'@'.($row->branch_id ?? '-') : $row->code)
            ->map(fn ($rows) => round($rows->sum('paise') / 100, 2))
            ->filter()
            ->sortKeys()
            ->all();
    }

    protected function assertLedgerHealthy(): void
    {
        app(LedgerPoster::class)->drain();

        foreach ((new LedgerHealthReport($this->theShop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'], abs($check['unexplained']), "{$check['label']}: ledger {$check['ledger']}, records {$check['records']}");
        }

        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'), 'Debits equal credits');
    }

    protected function startLedger(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $fresh = $this->theShop->fresh();
        $this->theShop = $fresh->ledger_started_at ? $fresh : StartLedger::handle(tap($fresh)->update(['ledger_enabled' => true]));
    }

    public function test_the_ledger_moves_the_value_into_transit_and_on_to_the_receiving_branch(): void
    {
        $this->startLedger();
        [$tea] = $this->stockedTea();
        $before = $this->balances(true);
        $this->assertSame(925.0, $before[Chart::INVENTORY.'@'.$this->main]);
        $this->assertSame(210.0, $before[Chart::INVENTORY.'@'.$this->mall->id]);

        $draft = $this->draft($tea, 12);
        $this->assertSame($before, $this->balances(true), 'A draft posts nothing');

        $transfer = StockTransfers::send($draft, auth()->id());
        $sent = $this->balances(true);
        $this->assertSame(730.0, $sent[Chart::STOCK_IN_TRANSIT.'@-']);
        $this->assertSame(195.0, $sent[Chart::INVENTORY.'@'.$this->main], 'The 3 left at 65');
        $this->assertSame(210.0, $sent[Chart::INVENTORY.'@'.$this->mall->id]);
        $this->assertLedgerHealthy();

        StockTransfers::receive($transfer, [$transfer->lines->first()->id => 11], 'One packet torn', auth()->id());
        $received = $this->balances(true);
        $this->assertArrayNotHasKey(Chart::STOCK_IN_TRANSIT.'@-', $received);
        $this->assertSame(210.0 + 665.0, $received[Chart::INVENTORY.'@'.$this->mall->id], 'What arrived, at the cost it left with');
        $this->assertSame(65.0, $received[Chart::WRITE_OFFS.'@'.$this->mall->id], 'The torn packet, at its batch\'s cost');
        $this->assertSame(1135.0 - 65.0, $this->balances()[Chart::INVENTORY]);
        $this->assertLedgerHealthy();
    }

    public function test_a_cancelled_transfer_reverses_its_transit_posting(): void
    {
        $this->startLedger();
        [$tea] = $this->stockedTea();
        $before = $this->balances(true);

        $transfer = StockTransfers::send($this->draft($tea, 12), auth()->id());
        $this->assertSame(730.0, $this->balances()[Chart::STOCK_IN_TRANSIT]);

        StockTransfers::cancel($transfer, 'Van broke down', auth()->id());
        $this->assertSame($before, $this->balances(true));
        $this->assertLedgerHealthy();
    }

    public function test_opening_stock_sent_and_received_keeps_the_ledger_whole(): void
    {
        $this->startLedger();
        BranchContext::current()->select($this->main);
        $tea = $this->tea(['stock_quantity' => 10]);
        $this->assertSame(400.0, $this->balances()[Chart::INVENTORY]);

        $transfer = StockTransfers::send($this->draft($tea, 4), auth()->id());
        $this->assertSame([240.0, 160.0], [$this->balances()[Chart::INVENTORY], $this->balances()[Chart::STOCK_IN_TRANSIT]]);
        $this->assertLedgerHealthy();

        StockTransfers::receive($transfer, [$transfer->lines->first()->id => 3], 'Lost one', auth()->id());
        $balances = $this->balances();
        $this->assertSame([360.0, 40.0], [$balances[Chart::INVENTORY], $balances[Chart::WRITE_OFFS]]);
        $this->assertArrayNotHasKey(Chart::STOCK_IN_TRANSIT, $balances);
        $this->assertLedgerHealthy();
        $this->assertStockHealthy();
    }

    // ── Who can, and when ─────────────────────────────────────────────

    public function test_the_stock_transfers_permission_gates_the_screens(): void
    {
        [$tea] = $this->stockedTea();
        $transfer = $this->draft($tea, 2);

        $clerk = $this->staff(['products', 'stock-ins']);
        $this->actingAs($clerk)->get(route('stock-transfers.index'))->assertForbidden();
        $this->actingAs($clerk)->get(route('stock-transfers.show', $transfer))->assertForbidden();
        $this->actingAs($clerk)->get(route('stock-ins.history'))->assertOk()->assertDontSee(route('stock-transfers.index'));

        $mover = $this->staff(['stock-ins', 'stock-transfers']);
        $this->actingAs($mover)->get(route('stock-transfers.index'))->assertOk()->assertSee($transfer->reference());
        $this->actingAs($mover)->get(route('stock-transfers.show', $transfer))->assertOk();
        $this->actingAs($mover)->get(route('stock-ins.history'))->assertSee(route('stock-transfers.index'));
    }

    public function test_staff_kept_to_one_branch_send_only_from_it_and_receive_only_into_it(): void
    {
        [$tea] = $this->stockedTea();
        $toMall = StockTransfers::send($this->draft($tea, 2), auth()->id());

        $atMall = $this->staff(['stock-transfers'], $this->mall->id);
        $this->actingAs($atMall);
        $this->assertSame('You can only send stock from your own branch, Mall.', $this->refusal(fn () => $this->draft($tea, 1, $this->main, $this->mall->id)));
        $this->assertSame('You can only send stock from your own branch, Mall.', $this->refusal(fn () => StockTransfers::cancel($toMall, 'no', $atMall->id)));
        StockTransfers::receive($toMall, [], null, $atMall->id);

        $toMain = StockTransfers::send($this->draft($tea, 1, $this->mall->id, $this->main), $atMall->id);
        $this->assertSame('Only Main can receive this transfer.', $this->refusal(fn () => StockTransfers::receive($toMain, [], null, $atMall->id)));

        // Their list shows only transfers touching Mall.
        $other = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Airport']);
        BranchContext::current()->forget();
        $this->actingAs($this->owner);
        $elsewhere = $this->draft($tea, 1, $this->main, $other->id);
        $this->actingAs($atMall)->get(route('stock-transfers.index', ['status' => 'all']))->assertSee($toMall->reference())->assertDontSee($elsewhere->reference());
    }

    public function test_with_one_stock_for_the_shop_there_is_nothing_to_transfer(): void
    {
        [$tea] = $this->stockedTea();
        $this->theShop->update(['branch_stock_enabled' => false]);

        $this->assertStringStartsWith('This shop keeps one stock for all its branches', $this->refusal(fn () => $this->draft($tea, 1)));
        $this->get(route('stock-transfers.index'))->assertOk()->assertSee('Transfers need stock kept per branch');
        $this->get(route('stock-transfers.create'))->assertNotFound();
    }

    // ── What a split batch and an open transfer hold fixed ────────────

    public function test_a_split_batch_keeps_its_cost_and_dates_and_a_transferred_batch_is_not_a_stock_in(): void
    {
        [$tea, $older] = $this->stockedTea();
        StockTransfers::receive(StockTransfers::send($this->draft($tea, 4), auth()->id()), [], null, auth()->id());
        $child = StockIn::where('origin', StockInOrigin::Transfer->value)->sole();
        $fields = ['quantity' => 10, 'vendor_id' => null, 'cost_price' => 60, 'selling_price' => 120, 'stock_date' => '2026-11-01', 'note' => 'checked'];

        $this->assertStringContainsString('went to another branch on TR-0001', $this->refusal(fn () => UpdateStockIn::handle($older->fresh(), ['cost_price' => 55] + $fields, auth()->id())));
        $this->assertStringContainsString('went to another branch on TR-0001', $this->refusal(fn () => UpdateStockIn::handle($older->fresh(), ['stock_date' => '2026-11-02'] + $fields, auth()->id())));
        $this->assertSame('checked', UpdateStockIn::handle($older->fresh(), $fields, auth()->id())->note, 'Anything else can still change');

        $this->assertStringContainsString('came from another branch on a transfer', $this->refusal(fn () => UpdateStockIn::handle($child, ['quantity' => 4, 'stock_date' => '2026-11-01'] + $fields, auth()->id())));
        $this->assertStringContainsString('came from another branch on a transfer', $this->refusal(fn () => CancelStockIn::handle($child, auth()->id(), 'no')));
        $this->assertStringContainsString('sent to another branch', $this->refusal(fn () => CancelStockIn::handle($older->fresh(), auth()->id(), 'no')));
    }

    public function test_a_branch_holding_stock_or_with_a_transfer_on_its_way_cannot_be_archived(): void
    {
        [$tea] = $this->stockedTea();
        $airport = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Airport']);
        BranchContext::current()->forget();

        $transfer = StockTransfers::send($this->draft($tea, 2, $this->main, $airport->id), auth()->id());
        Livewire::test('branches.index')->call('archive', $airport->id);
        $this->assertNull($airport->fresh()->archived_at, 'Receive or cancel the transfer first');

        StockTransfers::receive($transfer, [], null, auth()->id());
        Livewire::test('branches.index')->call('archive', $airport->id);
        $this->assertNull($airport->fresh()->archived_at, 'It holds stock now');

        StockTransfers::receive(StockTransfers::send($this->draft($tea, 2, $airport->id, $this->main), auth()->id()), [], null, auth()->id());
        Livewire::test('branches.index')->call('archive', $airport->id);
        $this->assertNotNull($airport->fresh()->archived_at);
    }

    // ── Low-stock email (B3) ──────────────────────────────────────────

    public function test_sending_a_transfer_is_never_mistaken_for_running_low(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$tea] = $this->stockedTea();

        $transfer = StockTransfers::send($this->draft($tea, 14), auth()->id());
        $this->sellAt($this->mall->id, $tea, 3);

        $this->assertSame([1, 14], [$tea->fresh()->stock_quantity, StockTransfers::inTransit($tea)], 'The count itself still dips while it travels');
        \Illuminate\Support\Facades\Mail::assertNothingQueued();

        StockTransfers::receive($transfer, [], null, auth()->id());
        $this->assertSame([15, 0], [$tea->fresh()->stock_quantity, StockTransfers::inTransit($tea)]);
        \Illuminate\Support\Facades\Mail::assertNothingQueued();

        // Even sending a branch's last few, with the count already near the line.
        $sugar = $this->tea(['name' => 'Sugar']);
        $this->receiveAt($this->main, $sugar, 4, 50, '2026-11-01');
        StockTransfers::send($this->draft($sugar, 4), auth()->id());
        $this->assertSame([0, 4], [$sugar->fresh()->stock_quantity, StockTransfers::inTransit($sugar)]);
        \Illuminate\Support\Facades\Mail::assertNothingQueued();
    }

    public function test_really_running_low_while_a_transfer_travels_still_emails_with_the_whole_shops_count(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        [$tea] = $this->stockedTea();

        StockTransfers::send($this->draft($tea, 3), auth()->id());
        $this->sellAt($this->main, $tea, 12);
        \Illuminate\Support\Facades\Mail::assertNothingQueued();

        $this->sellAt($this->mall->id, $tea, 1);
        \Illuminate\Support\Facades\Mail::assertQueued(\App\Mail\LowStockMail::class, fn ($mail) => $mail->items === [['name' => 'Loose Tea', 'stock' => '5']]);
        \Illuminate\Support\Facades\Mail::assertQueuedCount(1);
    }

    // ── The screens and the delivery note ─────────────────────────────

    public function test_the_screens_make_send_receive_and_print_a_transfer(): void
    {
        [$tea] = $this->stockedTea();

        Livewire::test('stock-transfers.form')
            ->assertSet('fromBranchId', (string) $this->main)
            ->assertSet('toBranchId', (string) $this->mall->id)
            ->set('search', 'Loose')
            ->assertSee('15 here')
            ->call('addProduct', $tea->id)
            ->set('lines.0.quantity', '20')
            ->call('save', true)
            ->assertHasErrors('lines.0');

        Livewire::test('stock-transfers.form')
            ->call('addProduct', $tea->id)
            ->set('lines.0.quantity', '6')
            ->set('note', 'Weekend rush')
            ->call('save', true)
            ->assertHasNoErrors()
            ->assertRedirect(route('stock-transfers.show', StockTransfer::sole()));

        $transfer = StockTransfer::sole();
        $this->assertSame([StockTransferStatus::Sent, 9], [$transfer->status, BranchStock::held($tea, $this->main)]);

        $this->get(route('stock-transfers.show', $transfer))->assertOk()->assertSee('On its way')->assertSee('from the batch stocked 01 Nov 2026');
        $this->assertStringStartsWith('%PDF', app(StockTransferPdfService::class)->render($transfer));

        Livewire::test('stock-transfers.show', ['transfer' => $transfer])
            ->call('openReceive')
            ->assertSet('received', [$transfer->lines->first()->id => '6'])
            ->call('receive')
            ->assertHasNoErrors();

        $this->assertSame([StockTransferStatus::Received, 9], [$transfer->fresh()->status, BranchStock::held($tea, $this->mall->id)]);
        $this->get(route('stock-transfers.index', ['status' => 'all']))->assertSee('TR-0001')->assertSee('Received');
        $this->assertStringStartsWith('%PDF', app(StockTransferPdfService::class)->render($transfer->fresh()));
    }
}
