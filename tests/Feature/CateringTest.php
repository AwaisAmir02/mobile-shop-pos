<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CateringEvents;
use App\Actions\CustomerDeposits;
use App\Actions\FoodSetup;
use App\Enums\CateringStatus;
use App\Models\CateringEvent;
use App\Models\Customer;
use App\Models\FoodIngredientUse;
use App\Models\SaleInstallment;
use App\Services\CateringQuotePdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** Catering (Food P2): quote options per head, confirm with a deposit, bill on the final headcount, instalments, cancellation. */
class CateringTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected Customer $khan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('catering');
        $this->khan = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Imran Khan', 'phone' => '03001234567']);
    }

    /** A walima for 200 on 20 Nov with Menu A (Rs 1,200 per head: Zinger 1 per head, plus a tent at Rs 15,000). */
    protected function event(): CateringEvent
    {
        $event = CateringEvents::save($this->shop, ['customer_id' => $this->khan->id, 'title' => 'Walima', 'event_date' => '2026-11-20', 'venue' => 'Model Town', 'guests_expected' => 200], $this->owner->id);
        CateringEvents::saveOption($event, 'Menu A', 1200, [
            ['kind' => 'dish', 'menu_item_id' => $this->zinger->id, 'portions_per_head' => 1],
            ['kind' => 'dish', 'name' => 'Raita'],
            ['kind' => 'extra', 'name' => 'Tent', 'amount' => 15000],
        ]);
        CateringEvents::saveOption($event, 'Menu B', 1500, [['kind' => 'dish', 'name' => 'Mutton karahi']]);

        return $event->fresh();
    }

    public function test_options_are_quoted_as_a_pdf_and_a_whatsapp_message(): void
    {
        $event = $this->event();
        CateringEvents::markQuoted($event);

        $this->assertSame(CateringStatus::Quoted, $event->fresh()->status);
        $this->assertSame([255000.0, 300000.0], $event->options->map(fn ($o) => $o->totalFor(200))->all());
        $this->assertStringStartsWith('%PDF', app(CateringQuotePdfService::class)->render($event));
        $text = CateringEvents::quoteText($event);
        $this->assertStringContainsString('Menu A: Rs 1,200 per head (Zinger burger, Raita), about Rs 255,000 in all', $text);
        $this->assertStringContainsString('Prices before any tax', $text);
    }

    public function test_confirming_takes_the_option_the_guarantee_and_a_deposit_held_for_the_customer(): void
    {
        $event = $this->event();
        CateringEvents::confirm($event, $event->options->first()->id, 180, 50000, 'cash', null, $this->owner->id);

        $event->refresh();
        $this->assertSame([CateringStatus::Confirmed, 180, 'Menu A'], [$event->status, $event->guests_guaranteed, $event->chosenOption->name]);
        $this->assertSame(50000.0, $event->depositsLeft());
        $this->assertSame(50000.0, CustomerDeposits::heldFor($this->khan->id));

        $this->expectException(ValidationException::class);
        CateringEvents::saveOption($event, 'Menu C', 900, []);
    }

    public function test_the_bill_is_for_the_final_headcount_never_below_the_guarantee_and_the_deposit_pays_first(): void
    {
        $event = $this->event();
        CateringEvents::confirm($event, $event->options->first()->id, 180, 50000, 'cash', null, $this->owner->id);

        // Only 150 came: billed for the guaranteed 180. 180 × 1,200 + 15,000 tent = 231,000.
        $sale = CateringEvents::bill($event->fresh(), 150, 0, 100000, 'cash', null, [], $this->owner->id);

        $this->assertSame([231000.0, 150000.0, 81000.0], [(float) $sale->total, $sale->amountPaid(), $sale->amountDue()]);
        $this->assertSame(180.0, (float) $sale->items()->first()->quantity);
        $this->assertSame(CateringStatus::Billed, $event->fresh()->status);
        $this->assertSame(0.0, CustomerDeposits::heldFor($this->khan->id), 'The deposit was spent on the bill.');
    }

    public function test_the_dishes_recipes_come_off_stock_for_the_headcount_without_stopping_the_bill(): void
    {
        $event = $this->event();
        CateringEvents::confirm($event, $event->options->first()->id, 50, 0, null, null, $this->owner->id);

        // The prep list first: 50 Zingers = 7.5 kg chicken and 50 buns.
        $this->assertEquals([$this->chicken->id => 7.5, $this->bun->id => 50], CateringEvents::ingredients($event->fresh()));

        // 80 came: 12 kg chicken wanted, 10 kg in stock.
        $sale = CateringEvents::bill($event->fresh(), 80, 0, 0, null, null, [], $this->owner->id);

        $this->assertSame(0.0, (float) $this->chicken->fresh()->stock_quantity);
        $short = FoodIngredientUse::where('sale_id', $sale->id)->where('shortfall', true)->sole();
        $this->assertSame(2.0, (float) $short->quantity);
        // 10 kg × 800 + 80 buns × 20 really left stock.
        $this->assertSame(9600.0, (float) $sale->items()->first()->line_cost);
    }

    public function test_tax_and_service_charge_use_the_catering_type_and_the_balance_can_go_on_instalments(): void
    {
        FoodSetup::saveSettings($this->shop->fresh(), ['food_dine_in' => true, 'food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_service_charge_percent' => 5, 'food_service_charge_types' => ['catering']]);
        $event = $this->event();
        CateringEvents::confirm($event, $event->options->last()->id, 100, 20000, 'cash', null, $this->owner->id);

        // 100 × 1,500 = 150,000 + 5% = 157,500 + 16% tax = 182,700; less the 20,000 deposit = 162,700 on two instalments.
        $sale = CateringEvents::bill($event->fresh(), 100, 0, 0, null, null, [['due_date' => '2026-12-20', 'amount' => 81350], ['due_date' => '2027-01-20', 'amount' => 81350]], $this->owner->id);

        $this->assertSame([7500.0, 25200.0, 182700.0], [(float) $sale->service_charge, (float) $sale->tax_amount, (float) $sale->total]);
        $this->assertSame(2, SaleInstallment::where('sale_id', $sale->id)->count());
    }

    public function test_the_cutoff_decides_whether_the_deposit_is_kept(): void
    {
        // Today is 10 Nov. The event on 20 Nov is 10 days away; a 7-day cutoff leaves the deposit with the customer.
        $far = $this->event();
        CateringEvents::confirm($far, $far->options->first()->id, 150, 30000, 'cash', null, $this->owner->id);
        $this->assertFalse(CateringEvents::cancel($far->fresh(), 'Called off'));
        $this->assertSame(30000.0, CustomerDeposits::heldFor($this->khan->id));

        // With a 14-day cutoff the next one's deposit is kept.
        $this->shop->update(['catering_forfeit_days' => 14]);
        $near = $this->event();
        CateringEvents::confirm($near, $near->options->first()->id, 150, 10000, 'cash', null, $this->owner->id);
        $this->assertTrue(CateringEvents::cancel($near->fresh(), 'Called off'));
        $this->assertSame(30000.0, CustomerDeposits::heldFor($this->khan->id), 'Only the first deposit is still held.');
    }

    public function test_cancelling_the_bill_confirms_the_event_again_with_its_deposit_and_stock_back(): void
    {
        $event = $this->event();
        CateringEvents::confirm($event, $event->options->first()->id, 10, 5000, 'cash', null, $this->owner->id);
        $sale = CateringEvents::bill($event->fresh(), 10, 0, 0, null, null, [], $this->owner->id);

        CancelSale::handle($sale, $this->owner->id, 'Wrong count');

        $this->assertSame(CateringStatus::Confirmed, $event->fresh()->status);
        $this->assertSame(5000.0, $event->fresh()->depositsLeft());
        $this->assertSame(10.0, (float) $this->chicken->fresh()->stock_quantity);
    }
}
