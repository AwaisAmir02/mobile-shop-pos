<?php

namespace Tests\Feature;

use App\Actions\AcceptWhatsAppOrder;
use App\Actions\ConsumeStockFifo;
use App\Actions\CreateSale;
use App\Actions\CreateStockIn;
use App\Actions\CreateStockWriteOff;
use App\Actions\Recipes;
use App\Actions\SalesOrders;
use App\Actions\UpdateSale;
use App\Enums\WhatsAppOrderStatus;
use App\Enums\WriteOffReason;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FoodIngredientUse;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\WhatsAppContact;
use App\Models\WhatsAppOrder;
use App\Models\WhatsAppOrderItem;
use App\ReportQueries\StockMovementHealth;
use App\Support\BranchContext;
use App\Support\BranchStock;
use App\Support\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\MeasuredFixtures;
use Tests\TestCase;

/**
 * Round B, B1: with per-branch stock switched on, a branch sells only its own
 * batches and refuses what it can't cover, naming the branches that have it
 * (decision Q1). Online orders sell from Main. Switched off (the default,
 * decision Q8) every sale behaves exactly as before.
 */
class BranchSellingTest extends TestCase
{
    use MeasuredFixtures, RefreshDatabase;

    protected Shop $theShop;

    protected int $main;

    protected Branch $mall;

    protected function setUp(): void
    {
        parent::setUp();

        $this->theShop = $this->shop();
        $this->main = BranchContext::current()->mainBranchIdFor($this->theShop->id);
        $this->mall = Branch::create(['shop_id' => $this->theShop->id, 'name' => 'Mall']);
        BranchContext::current()->forget();
    }

    protected function switchOn(): void
    {
        $this->theShop->update(['branch_stock_enabled' => true]);
    }

    protected function workAt(?int $branchId): void
    {
        BranchContext::current()->select($branchId);
    }

    protected function tea(): Product
    {
        return Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Tea', 'price' => 100, 'cost_price' => 40, 'stock_quantity' => 0, 'details' => ['category' => null]]);
    }

    /** Received at whichever branch is selected. */
    protected function receive(Product $product, mixed $quantity, float $cost = 60): StockIn
    {
        return CreateStockIn::handle([['product_id' => $product->id, 'quantity' => $quantity, 'cost_price' => $cost, 'selling_price' => 120.0]], null, 'paid', null, now()->toDateString(), null, auth()->id())->first();
    }

    /** Tea with 10 at Main and 3 at Mall. */
    protected function stockedTea(): array
    {
        $tea = $this->tea();
        $this->workAt($this->main);
        $atMain = $this->receive($tea, 10, 60);
        $this->workAt($this->mall->id);
        $atMall = $this->receive($tea, 3, 70);

        return [$tea->fresh(), $atMain, $atMall];
    }

    protected function sell(Product $product, mixed $quantity, array $attributes = []): Sale
    {
        return CreateSale::handle(lines: [['product_id' => $product->id, 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]], invoiceDiscount: 0, customerId: null, userId: auth()->id(), saleDate: now()->toDateString(), amountPaid: 0, attributes: $attributes, paymentMethod: 'cash');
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

    protected function assertAllHealthy(): void
    {
        $health = new StockMovementHealth($this->theShop->id);
        $this->assertSame([], $health->mismatches()->map(fn ($r) => (array) $r)->all(), 'Movements add up to stock');
        $this->assertSame([], $health->uncovered()->map(fn ($r) => (array) $r)->all(), 'Batches hold the stock');
        $this->assertSame([], $health->branchMismatches()->map(fn ($r) => (array) $r)->all(), 'Each branch matches the log');
    }

    // ── Off: nothing changes ──────────────────────────────────────────

    public function test_switched_off_a_branch_still_sells_from_the_shops_one_pool(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->assertFalse(BranchStock::isOn($this->theShop->id));
        $this->workAt($this->mall->id);

        $sale = $this->sell($tea, 12);

        $this->assertSame($this->mall->id, $sale->branch_id);
        $this->assertSame([0, 1], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining], 'Oldest first across every branch, as before');
        $this->assertSame('Only 1 left in stock for Loose Tea.', $this->refusal(fn () => $this->sell($tea->fresh(), 2)));
        $this->assertNull(BranchStock::sellingPool($this->theShop->id));
    }

    // ── On: each branch sells its own batches ─────────────────────────

    public function test_a_branch_sells_only_its_own_batches(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);

        $sale = $this->sell($tea, 2);

        $this->assertSame($this->mall->id, $sale->branch_id);
        $this->assertSame([$atMall->id], $sale->items->pluck('stock_in_id')->all());
        $this->assertSame('70.00', $sale->items->first()->cost_price);
        $this->assertSame([10, 1], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
        $this->assertSame(11, $tea->fresh()->stock_quantity, 'The product still carries the shop\'s whole stock');
        $this->assertAllHealthy();
    }

    public function test_a_branch_short_on_stock_refuses_and_names_the_branches_that_have_it(): void
    {
        [$tea] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);

        $this->assertSame('Only 3 of Loose Tea at Mall. Main has 10.', $this->refusal(fn () => $this->sell($tea, 5)));

        $this->sell($tea, 3);
        $this->assertSame('No Loose Tea at Mall. Main has 10.', $this->refusal(fn () => $this->sell($tea->fresh(), 1)));

        $this->workAt($this->main);
        $this->sell($tea->fresh(), 10);
        $this->assertSame('No Loose Tea at Main. No other branch has any.', $this->refusal(fn () => $this->sell($tea->fresh(), 1)));
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('branch_id', $this->mall->id)->count(), 'The refused sales left nothing behind');
    }

    public function test_the_fifo_walk_itself_refuses_a_branch_pool_it_cannot_cover_and_never_takes_another_branchs_batch(): void
    {
        [$tea, $atMain] = $this->stockedTea();
        $this->switchOn();

        $this->assertSame('Only 3 of Loose Tea at Mall. Main has 10.', $this->refusal(fn () => ConsumeStockFifo::handle($tea, 4, $this->mall->id)));
        $this->assertSame([['stock_in_id' => $atMain->id, 'quantity' => 2, 'cost_price' => 60.0, 'selling_price' => 120.0]], array_map(fn ($a) => array_intersect_key($a, array_flip(['stock_in_id', 'quantity', 'cost_price', 'selling_price'])), ConsumeStockFifo::preview($tea, 2, $this->main)));

        // A batch picked by hand at another branch is refused.
        $this->workAt($this->mall->id);
        $this->assertStringContainsString('another branch', $this->refusal(fn () => CreateStockWriteOff::handle($tea, 1, WriteOffReason::Damaged, null, auth()->id(), now()->toDateString(), $atMain->id)));
        $this->assertSame(10, $atMain->fresh()->quantity_remaining);
    }

    public function test_write_offs_at_a_branch_come_out_of_its_own_stock(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);

        $writeOff = CreateStockWriteOff::handle($tea, 2, WriteOffReason::Damaged, null, auth()->id(), now()->toDateString());

        $this->assertSame([$atMall->id], $writeOff->items->pluck('stock_in_id')->all());
        $this->assertSame('Only 1 of Loose Tea at Mall. Main has 10.', $this->refusal(fn () => CreateStockWriteOff::handle($tea->fresh(), 4, WriteOffReason::Damaged, null, auth()->id(), now()->toDateString())));
        $this->assertSame(10, $atMain->fresh()->quantity_remaining);
        $this->assertAllHealthy();
    }

    // ── Editing a sale ────────────────────────────────────────────────

    public function test_editing_a_sale_puts_its_stock_back_and_sells_again_from_its_own_branch(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);
        $sale = $this->sell($tea, 2);

        // Edited by the owner looking at every branch (where a new sale would be Main's): still Mall's sale, still Mall's shelves.
        $this->workAt(null);
        $buyer = Customer::create(['shop_id' => $this->theShop->id, 'name' => 'Buyer', 'phone' => '03001112222'])->id;
        $line = fn ($quantity) => [['product_id' => $tea->id, 'product_name' => 'Loose Tea', 'product_type' => 'grocery', 'quantity' => $quantity, 'discount' => 0.0, 'custom_price' => null]];

        $this->assertSame('Only 3 of Loose Tea at Mall. Main has 10.', $this->refusal(fn () => UpdateSale::handle($sale, $line(4), 0, $buyer, auth()->id(), now()->toDateString())));
        $this->assertSame([10, 1], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining], 'A refused edit changes nothing');

        $edited = UpdateSale::handle($sale->fresh(), $line(3), 0, $buyer, auth()->id(), now()->toDateString());

        $this->assertSame([$atMall->id], $edited->items()->pluck('stock_in_id')->all());
        $this->assertSame([10, 0], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
        $this->assertAllHealthy();
    }

    // ── Recipes ───────────────────────────────────────────────────────

    public function test_a_recipe_draws_on_its_documents_branch_and_what_that_branch_lacks_is_a_shortfall(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);
        $cup = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Cup', 'price' => 10, 'cost_price' => 1, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->receive($cup, 1, 1);
        $sale = $this->sell($cup->fresh(), 1);

        // Taken by the owner looking at Main: the bill is Mall's, so Mall's tea.
        $this->workAt($this->main);
        $worth = Recipes::take($tea->id, 5, $this->theShop->id, now()->toDateString(), ['sale_id' => $sale->id]);

        $this->assertSame(210.0, $worth, 'Mall\'s 3 at 70');
        $this->assertSame([10, 0], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
        $this->assertSame(2.0, (float) FoodIngredientUse::where('sale_id', $sale->id)->where('shortfall', true)->sole()->quantity);

        Recipes::giveBackForSale($sale);
        $this->assertSame([10, 3], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
        $this->assertAllHealthy();
    }

    // ── Availability ──────────────────────────────────────────────────

    public function test_availability_is_per_branch_and_online_orders_hold_only_at_main(): void
    {
        [$tea] = $this->stockedTea();
        $this->switchOn();
        $customer = Customer::create(['shop_id' => $this->theShop->id, 'name' => 'Buyer', 'phone' => '03001112222']);

        // A sales order booked at Mall holds Mall's stock, and is refused past it.
        $this->workAt($this->mall->id);
        $order = SalesOrders::save(null, $customer->id, [['product_id' => $tea->id, 'quantity' => 2, 'unit_price' => 100]], null, null, null, auth()->id());
        $this->assertSame($this->mall->id, $order->branch_id);
        $this->assertStringContainsString('Only 1 of Loose Tea is free to book', $this->refusal(fn () => SalesOrders::save(null, $customer->id, [['product_id' => $tea->id, 'quantity' => 2, 'unit_price' => 100]], null, null, null, auth()->id())));

        // A pending WhatsApp order holds at Main only.
        $contact = WhatsAppContact::create(['shop_id' => $this->theShop->id, 'wa_id' => '923001234567', 'profile_name' => 'Ali', 'last_inbound_at' => now()]);
        $wa = WhatsAppOrder::create(['shop_id' => $this->theShop->id, 'whatsapp_contact_id' => $contact->id, 'status' => WhatsAppOrderStatus::Pending, 'submitted_at' => now(), 'delivery_address' => 'Lahore']);
        WhatsAppOrderItem::create(['shop_id' => $this->theShop->id, 'whatsapp_order_id' => $wa->id, 'product_id' => $tea->id, 'product_name' => 'Loose Tea', 'quantity' => 4, 'quoted_unit_price' => 100]);

        $tea = $tea->fresh();
        $this->assertSame(1, StockAvailability::freeFor($tea, pool: $this->mall->id));
        $this->assertSame(6, StockAvailability::freeFor($tea, pool: $this->main));
        $this->assertSame(7, StockAvailability::freeFor($tea), 'Off, one figure for the shop: 13 less 2 less 4');

        // Delivered from, and recorded at, the branch that booked it.
        $sale = SalesOrders::deliver($order->fresh(), [$order->lines->first()->id => 2], 0, null, null, auth()->id());
        $this->assertSame($this->mall->id, $sale->branch_id);
    }

    // ── Online orders sell from Main ──────────────────────────────────

    public function test_an_accepted_whatsapp_order_is_mains_sale_whoever_accepts_it(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $contact = WhatsAppContact::create(['shop_id' => $this->theShop->id, 'wa_id' => '923001234567', 'profile_name' => 'Ali', 'last_inbound_at' => now()]);
        $order = WhatsAppOrder::create(['shop_id' => $this->theShop->id, 'whatsapp_contact_id' => $contact->id, 'status' => WhatsAppOrderStatus::Pending, 'submitted_at' => now(), 'delivery_address' => 'Lahore']);
        WhatsAppOrderItem::create(['shop_id' => $this->theShop->id, 'whatsapp_order_id' => $order->id, 'product_id' => $tea->id, 'product_name' => 'Loose Tea', 'quantity' => 2, 'quoted_unit_price' => 100]);

        // Even with the switch off, the sale is Main's (it used to land wherever the staff member worked).
        $this->workAt($this->mall->id);
        $sale = AcceptWhatsAppOrder::handle($order, [['product_id' => $tea->id, 'quantity' => 2, 'discount' => 0.0, 'custom_price' => 100.0]], 0, null, 200, auth()->id(), 'cash');

        $this->assertSame($this->main, $sale->branch_id);
        $this->assertSame([$atMain->id], $sale->items->pluck('stock_in_id')->all());
        $this->assertSame([8, 3], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
    }

    public function test_online_prices_and_stock_come_from_main(): void
    {
        [$tea] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);

        $this->assertSame($this->main, BranchStock::onlinePool($this->theShop->id));
        $this->assertSame($this->mall->id, BranchStock::sellingPool($this->theShop->id));
        $this->assertSame([10.0, 3.0], [(float) BranchStock::held($tea, $this->main), (float) BranchStock::held($tea, $this->mall->id)]);
        $this->assertSame(120.0, $tea->currentSellingPrice(BranchStock::onlinePool($this->theShop->id)));
        $this->assertSame([$tea->id => 120.0], Product::sellingPricesFor(collect([$tea]), $this->main));
    }

    // ── The register ──────────────────────────────────────────────────

    public function test_the_register_says_which_branch_it_sells_from_and_lists_only_its_stock(): void
    {
        [$tea] = $this->stockedTea();
        $sugar = Product::create(['shop_id' => $this->theShop->id, 'type' => 'grocery', 'name' => 'Loose Sugar', 'price' => 50, 'cost_price' => 30, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        $this->workAt($this->main);
        $this->receive($sugar, 5, 30);

        // Off: no indicator, and every product in the shop is listed.
        $this->workAt($this->mall->id);
        Livewire::test('sales.create')->assertDontSee('Selling from')->set('search', 'Loose')->assertSee('Loose Tea')->assertSee('Loose Sugar');

        $this->switchOn();
        Livewire::test('sales.create')
            ->assertSeeHtml('data-selling-from')->assertSee('Mall')
            ->set('search', 'Loose')->assertSee('Loose Tea')->assertSee('3 in stock')->assertDontSee('Loose Sugar')
            ->call('addToCart', $sugar->id)->assertSet('cart', []);

        $this->workAt(null);
        Livewire::test('sales.create')->assertSee('this sale is recorded at Main');
    }

    public function test_a_sale_rung_up_at_the_register_is_the_branchs_and_its_cart_stops_at_the_branchs_stock(): void
    {
        [$tea, $atMain, $atMall] = $this->stockedTea();
        $this->switchOn();
        $this->workAt($this->mall->id);

        Livewire::test('sales.create')
            ->call('addToCart', $tea->id)->assertSet('cart.'.$tea->id.'.max_stock', 3)
            ->call('addToCart', $tea->id)->call('addToCart', $tea->id)->call('addToCart', $tea->id)
            ->assertSet('cart.'.$tea->id.'.quantity', 3)
            ->set('amountPaidNow', '360')
            ->call('completeSale')->assertHasNoErrors();

        $sale = Sale::sole();
        $this->assertSame($this->mall->id, $sale->branch_id);
        $this->assertSame([10, 0], [$atMain->fresh()->quantity_remaining, $atMall->fresh()->quantity_remaining]);
    }
}
