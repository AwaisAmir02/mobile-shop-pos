<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\Layaways;
use App\Enums\LayawayStatus;
use App\Enums\RetailTool;
use App\Models\CustomerDeposit;
use App\Models\Layaway;
use App\Support\StockAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RetailCounterFixtures;
use Tests\TestCase;

/**
 * Layaway: items put aside for a customer against deposits. They stay in
 * stock but are held from the register; pickup bills them with the deposits
 * used on the bill; letting one go refunds or keeps the deposits.
 */
class LayawayTest extends TestCase
{
    use RefreshDatabase, RetailCounterFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRetailShop();
    }

    protected function putAside(int $quantity = 2, float $deposit = 1000): Layaway
    {
        return Layaways::create($this->customer, [['product_id' => $this->kurta->id, 'quantity' => $quantity]], null, null, $deposit, 'cash', null, $this->owner->id);
    }

    public function test_the_screen_puts_items_aside_with_a_deposit(): void
    {
        $this->assertTrue($this->shop->usesTool(RetailTool::Layaway));

        Livewire::test('layaways.index')
            ->call('openForm')
            ->set('customerId', (string) $this->customer->id)
            ->set('search', 'Lawn')
            ->assertSee('Lawn Kurta')
            ->call('addProduct', $this->kurta->id)
            ->call('addProduct', $this->kurta->id)
            ->set('lines.0.unit_price', '1800')
            ->set('deposit', '1000')
            ->call('save')
            ->assertHasNoErrors();

        $layaway = Layaway::with('lines', 'deposits')->firstOrFail();
        $this->assertSame(3600.0, $layaway->total());
        $this->assertSame(1000.0, $layaway->deposited());
        $this->get(route('layaways.show', $layaway))->assertOk()->assertSee('LAY-')->assertSee('Lawn Kurta');
    }

    public function test_held_items_cant_be_sold_at_the_register_or_put_aside_twice(): void
    {
        $this->putAside(48);

        $this->assertSame(2, StockAvailability::freeFor($this->kurta->fresh()));

        Livewire::test('sales.create')
            ->call('addToCart', $this->kurta->id)
            ->set("cart.{$this->kurta->id}.quantity", '3')
            ->set('amountPaidNow', '6000')
            ->call('completeSale')
            ->assertHasErrors("cart.{$this->kurta->id}.quantity");

        $this->expectException(ValidationException::class);
        $this->putAside(3, 0);
    }

    public function test_pickup_bills_the_items_and_uses_the_deposits(): void
    {
        $layaway = $this->putAside();
        Layaways::addDeposit($layaway->fresh(), 500, 'cash', null, $this->owner->id);

        $sale = Layaways::pickUp($layaway->fresh(), 2500, 'cash', null, $this->owner->id);

        $this->assertSame('4000.00', $sale->total);
        $this->assertSame(4000.0, (float) $sale->amountPaid());
        $this->assertSame(LayawayStatus::Collected, $layaway->fresh()->status);
        $this->assertSame(48, (int) $this->kurta->fresh()->stock_quantity);
        $this->assertSame(0.0, CustomerDeposit::where('layaway_id', $layaway->id)->get()->sum(fn ($d) => $d->remaining()));

        // Cancelling the bill puts it back on hold, deposits and all.
        CancelSale::handle($sale->fresh(), $this->owner->id, 'Mistake');
        $layaway->refresh()->load('deposits');
        $this->assertSame(LayawayStatus::Open, $layaway->status);
        $this->assertSame(1500.0, $layaway->deposited());
    }

    public function test_deposits_cant_be_more_than_the_total(): void
    {
        $layaway = $this->putAside(1, 1500);

        $this->expectException(ValidationException::class);
        Layaways::addDeposit($layaway->fresh(), 600, 'cash', null, $this->owner->id);
    }

    public function test_letting_it_go_refunds_or_keeps_the_deposit_and_frees_the_stock(): void
    {
        $refunded = $this->putAside();
        Layaways::cancel($refunded, false, 'cash', null);
        $this->assertSame(LayawayStatus::Cancelled, $refunded->fresh()->status);
        $this->assertSame('1000.00', CustomerDeposit::where('layaway_id', $refunded->id)->firstOrFail()->refunded);

        $kept = $this->putAside();
        Livewire::test('layaways.show', ['layaway' => $kept])
            ->set('cancelChoice', 'keep')
            ->call('cancelLayaway')
            ->assertHasNoErrors();
        $this->assertSame('1000.00', CustomerDeposit::where('layaway_id', $kept->id)->firstOrFail()->forfeited);

        $this->assertSame(50, StockAvailability::freeFor($this->kurta->fresh()));
    }
}
