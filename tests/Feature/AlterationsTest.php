<?php

namespace Tests\Feature;

use App\Actions\Alterations;
use App\Actions\CancelSale;
use App\Enums\AlterationStatus;
use App\Enums\RetailTool;
use App\Enums\SaleLineKind;
use App\Models\Alteration;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RetailCounterFixtures;
use Tests\TestCase;

/**
 * Clothing alterations: taken in with a charge and pickup date, marked ready
 * (with a WhatsApp link from the shop's own phone), collected by billing the
 * charge as one line; cancelling that bill makes it ready again.
 */
class AlterationsTest extends TestCase
{
    use RefreshDatabase, RetailCounterFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRetailShop();
    }

    public function test_only_clothing_shops_have_it(): void
    {
        $this->assertTrue($this->shop->usesTool(RetailTool::Alterations));
        $this->get(route('alterations.index'))->assertOk()->assertSee('Take in an Alteration');

        $kiryana = Shop::create(['name' => 'Kiryana', 'business_category' => 'kiryana']);
        $this->actingAs(User::factory()->create(['shop_id' => $kiryana->id, 'is_owner' => true]));
        $this->assertFalse($kiryana->usesTool(RetailTool::Alterations));
        $this->get(route('alterations.index'))->assertNotFound();
    }

    public function test_take_in_ready_and_collect_on_account(): void
    {
        Livewire::test('alterations.index')
            ->call('openForm')
            ->set('customerId', (string) $this->customer->id)
            ->set('description', 'Shalwar hem up 2 inches')
            ->set('charge', '350')
            ->set('pickupOn', now()->addDays(2)->toDateString())
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Shalwar hem up 2 inches');

        $alteration = Alteration::firstOrFail();
        $this->assertSame(AlterationStatus::Received, $alteration->status);

        Livewire::test('alterations.index')->call('markReady', $alteration->id)->assertSee('data-ready-whatsapp', false);
        $this->assertSame(AlterationStatus::Ready, $alteration->fresh()->status);
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', Alterations::readyLink($alteration->fresh(), 'Libas'));

        Livewire::test('alterations.index')
            ->call('startCollect', $alteration->id)
            ->set('collectMethod', 'unpaid')
            ->call('collect')
            ->assertHasNoErrors();

        $alteration->refresh();
        $sale = $alteration->sale;
        $this->assertSame(AlterationStatus::Collected, $alteration->status);
        $this->assertSame('350.00', $sale->total);
        $this->assertSame(0.0, (float) $sale->amountPaid());
        $this->assertSame($this->customer->id, $sale->customer_id);
        $this->assertSame(SaleLineKind::Custom, $sale->items()->firstOrFail()->line_kind);
    }

    public function test_cancelling_the_bill_makes_it_ready_again(): void
    {
        $alteration = Alterations::create($this->customer, 'Kameez taken in', 500, now()->toDateString(), null, $this->owner->id);
        $sale = Alterations::collect($alteration, 500, 'cash', null, $this->owner->id);

        CancelSale::handle($sale->fresh(), $this->owner->id, 'Wrong customer');

        $alteration->refresh();
        $this->assertSame(AlterationStatus::Ready, $alteration->status);
        $this->assertNull($alteration->sale_id);
    }

    public function test_a_closed_one_cant_be_collected_or_cancelled_again(): void
    {
        $alteration = Alterations::create($this->customer, 'Sleeves shortened', 200, now()->toDateString(), null, $this->owner->id);
        Alterations::cancel($alteration);

        $this->expectException(ValidationException::class);
        Alterations::collect($alteration, 200, 'cash', null, $this->owner->id);
    }

    public function test_pickup_before_it_came_in_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        Alterations::create($this->customer, 'Hem', 100, now()->toDateString(), now()->subDay()->toDateString(), $this->owner->id);
    }
}
