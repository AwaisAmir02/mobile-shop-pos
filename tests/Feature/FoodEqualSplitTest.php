<?php

namespace Tests\Feature;

use App\Actions\FoodEqualSplits;
use App\Actions\FoodOrders;
use App\Enums\FoodOrderStatus;
use App\Models\FoodOrder;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * Splitting a food bill equally: one bill for the whole order, paid in N
 * equal parts (the last part takes any leftover paisa), each part its own
 * payment and way of paying, with one tax rate per bill.
 */
class FoodEqualSplitTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected FoodOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
        $this->order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id, 'waiter_id' => $this->bilal->id], $this->owner->id);
        FoodOrders::addMenuItem($this->order, $this->zinger->id, 2, [$this->regular()]);
        FoodOrders::addMenuItem($this->order, $this->fries->id, 1);
    }

    public function test_the_parts_are_equal_to_the_paisa_with_the_remainder_last(): void
    {
        $this->assertSame([483.33, 483.33, 483.34], FoodEqualSplits::amounts(1450, 3));
        $this->assertSame([725.0, 725.0], FoodEqualSplits::amounts(1450, 2));
        $this->assertSame([483.33, 483.33, 483.34], FoodEqualSplits::preview($this->order, 3, 0, 0, ['cash', 'cash', 'cash'])['parts']);
    }

    public function test_one_bill_is_made_with_a_payment_for_each_part(): void
    {
        $sale = FoodEqualSplits::bill($this->order, 3, ['cash', (string) $this->meezan->id, 'cash'], 0, 0, $this->owner->id);

        $this->assertSame(1, Sale::count());
        $this->assertSame(1450.0, (float) $sale->total);
        $payments = $sale->payments()->orderBy('id')->get();
        $this->assertSame([483.33, 483.33, 483.34], $payments->map(fn ($p) => (float) $p->amount)->all());
        $this->assertSame([null, $this->meezan->id, null], $payments->pluck('shop_account_id')->all());
        $this->assertEqualsWithDelta(0.0, (float) $sale->fresh()->amountDue(), 0.001);
        $this->assertSame(FoodOrderStatus::Billed, $this->order->fresh()->status);
    }

    public function test_an_unpaid_part_needs_a_customer_and_mixed_tax_rates_are_refused(): void
    {
        try {
            FoodEqualSplits::bill($this->order, 2, ['cash', 'unpaid'], 0, 0, $this->owner->id);
            $this->fail('Part paid with no customer');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('choose the customer', $e->errors()['shares.0.amount_paid'][0]);
        }

        $this->shop->update(['sales_tax_enabled' => true, 'sales_tax_rate' => 16, 'sales_tax_card_rate' => 8]);
        try {
            FoodEqualSplits::bill($this->order->fresh(), 2, ['cash', (string) $this->meezan->id], 0, 0, $this->owner->id);
            $this->fail('Two tax rates on one bill');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('equal.parts', $e->errors());
        }

        $this->assertSame(0, Sale::count());
        $this->expectException(ValidationException::class);
        FoodEqualSplits::bill($this->order->fresh(), 1, ['cash'], 0, 0, $this->owner->id);
    }

    public function test_the_order_screen_splits_equally(): void
    {
        Livewire::test('food-orders.show', ['order' => $this->order])
            ->call('splitEqually')
            ->set('equal.parts', '2')
            ->assertSee('Rs 725')
            ->call('billEqually')
            ->assertHasNoErrors();

        $sale = Sale::firstOrFail();
        $this->assertSame(2, $sale->payments()->count());
        $this->assertSame(FoodOrderStatus::Billed, $this->order->fresh()->status);
    }
}
