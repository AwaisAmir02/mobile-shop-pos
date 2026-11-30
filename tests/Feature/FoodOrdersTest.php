<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\FoodOrders;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\SaleLineKind;
use App\Enums\SaleSource;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\Sale;
use App\Support\Quantity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** Food orders: opening, the menu with add-ons, kitchen tickets, voids, billing and split bills. */
class FoodOrdersTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
    }

    protected function dineIn(?int $tableId = null): FoodOrder
    {
        return FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $tableId ?? $this->t1->id, 'waiter_id' => $this->bilal->id], $this->owner->id);
    }

    public function test_orders_get_a_token_number_each_day_and_a_table_takes_one_open_order(): void
    {
        $first = $this->dineIn();
        $second = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);

        $this->assertSame([1, 2], [$first->number, $second->number]);

        try {
            $this->dineIn();
            $this->fail('A taken table was given a second order.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('T1 already has an open order', $e->errors()['tableId'][0]);
        }

        $this->travelTo(now()->addDay());
        $this->assertSame(1, FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id)->number);
    }

    public function test_an_item_with_a_required_size_needs_one_and_add_ons_add_to_its_price(): void
    {
        $order = $this->dineIn();

        try {
            FoodOrders::addMenuItem($order, $this->zinger->id, 1, []);
            $this->fail('A Zinger was added without a size.');
        } catch (ValidationException $e) {
            $this->assertSame('Choose a size for Zinger burger.', $e->errors()['options'][0]);
        }

        $line = FoodOrders::addMenuItem($order, $this->zinger->id, 1, [...$this->optionIds('Large'), ...$this->optionIds('Extra cheese')], 'No mayo');

        $this->assertSame(900.0, (float) $line->unit_price);
        $this->assertSame('Large, Extra cheese', $line->modifierText());
        $this->assertSame('No mayo', $line->note);
    }

    public function test_the_same_item_with_the_same_choices_counts_up_on_one_line_until_it_is_sent(): void
    {
        $order = $this->dineIn();
        FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()]);
        FoodOrders::addMenuItem($order, $this->zinger->id, 2, [$this->regular()]);
        FoodOrders::send($order);
        FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()]);

        $this->assertSame(['3.000', '1.000'], FoodOrderItem::where('food_order_id', $order->id)->orderBy('id')->pluck('quantity')->all());
    }

    public function test_sending_puts_every_new_line_on_one_ticket_and_the_kitchen_marks_them_ready(): void
    {
        $order = $this->dineIn();
        FoodOrders::addMenuItem($order, $this->zinger->id, 2, [$this->regular()]);
        FoodOrders::addMenuItem($order, $this->fries->id, 1);

        $this->assertSame(1, FoodOrders::send($order));
        $this->assertNull(FoodOrders::send($order), 'Nothing new to send.');

        $lines = FoodOrderItem::where('food_order_id', $order->id)->get();
        $this->assertSame([FoodItemStatus::Sent, FoodItemStatus::Sent], $lines->pluck('status')->all());
        $this->assertSame([1, 1], $lines->pluck('kot_number')->all());

        FoodOrders::markReady($lines->first());
        $this->assertSame(FoodItemStatus::Ready, $lines->first()->fresh()->status);

        FoodOrders::addMenuItem($order, $this->fries->id, 1);
        $this->assertSame(2, FoodOrders::send($order), 'The next send is the next ticket.');
    }

    public function test_a_line_the_kitchen_has_is_voided_with_a_reason_and_never_billed(): void
    {
        $order = $this->dineIn();
        $fries = FoodOrders::addMenuItem($order, $this->fries->id, 1);
        FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()]);
        FoodOrders::send($order);

        try {
            FoodOrders::setQuantity($fries->fresh(), 2);
            $this->fail('A sent line was changed.');
        } catch (ValidationException) {
        }

        try {
            FoodOrders::void($fries->fresh(), '', $this->owner->id);
            $this->fail('Voided without a reason.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('voidReason', $e->errors());
        }

        FoodOrders::void($fries->fresh(), 'Customer changed their mind', $this->owner->id);
        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [FoodOrderItem::where('menu_item_id', $this->zinger->id)->value('id') => 1], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame(600.0, (float) $sale->total);
        $this->assertSame(FoodItemStatus::Void, $fries->fresh()->status);
    }

    public function test_billing_makes_a_food_sale_takes_the_recipe_and_closes_the_order(): void
    {
        $order = $this->dineIn();
        $zinger = FoodOrders::addMenuItem($order, $this->zinger->id, 2, [$this->regular()]);
        $drink = FoodOrders::addProduct($order, $this->drink->id, 2);

        [$sale] = FoodOrders::bill($order, [['quantities' => [$zinger->id => 2, $drink->id => 2], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame(SaleSource::FoodOrder, $sale->source);
        $this->assertSame($order->id, $sale->food_order_id);
        $this->assertSame(1400.0, (float) $sale->total);
        $this->assertSame(1400.0, $sale->amountPaid());
        $this->assertSame(FoodOrderStatus::Billed, $order->fresh()->status);

        $menuLine = $sale->items()->where('line_kind', SaleLineKind::Menu->value)->sole();
        $this->assertSame('Zinger burger (Regular)', $menuLine->product_name);
        // 2 × (0.15 kg × 800 + 1 bun × 20) = 280.
        $this->assertSame(280.0, (float) $menuLine->line_cost);
        $this->assertSame(140.0, (float) $menuLine->cost_price);
        $this->assertSame(9.7, (float) $this->chicken->fresh()->stock_quantity);
        $this->assertSame(98.0, (float) $this->bun->fresh()->stock_quantity);
        $this->assertSame(22.0, (float) $this->drink->fresh()->stock_quantity);
    }

    public function test_a_split_bill_makes_one_sale_per_share_with_its_own_payment(): void
    {
        $order = $this->dineIn();
        $zinger = FoodOrders::addMenuItem($order, $this->zinger->id, 3, [$this->regular()]);
        $fries = FoodOrders::addMenuItem($order, $this->fries->id, 1);

        $sales = FoodOrders::bill($order, [
            ['quantities' => [$zinger->id => 2], 'payment_method' => 'cash'],
            ['quantities' => [$zinger->id => 1, $fries->id => 1], 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id],
        ], $this->owner->id);

        $this->assertCount(2, $sales);
        $this->assertSame([1200.0, 850.0], array_map(fn (Sale $s) => (float) $s->total, $sales));
        $this->assertSame([null, $this->meezan->id], array_map(fn (Sale $s) => $s->payments()->first()->shop_account_id, $sales));
        // The Zinger line was split into one line per share.
        $this->assertSame([$sales[0]->id => '2.000', $sales[1]->id => '1.000'], FoodOrderItem::where('menu_item_id', $this->zinger->id)->orderBy('sale_id')->pluck('quantity', 'sale_id')->all());
        $this->assertSame(9.55, (float) $this->chicken->fresh()->stock_quantity);
    }

    public function test_the_shares_must_add_up_to_everything_on_the_order(): void
    {
        $order = $this->dineIn();
        $zinger = FoodOrders::addMenuItem($order, $this->zinger->id, 2, [$this->regular()]);

        try {
            FoodOrders::bill($order, [['quantities' => [$zinger->id => 1], 'payment_method' => 'cash']], $this->owner->id);
            $this->fail('Billed half the order.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Zinger burger is 2, the shares have 1', $e->errors()['shares'][0]);
        }

        $this->assertSame(0, Sale::count());
        $this->assertSame(10.0, (float) $this->chicken->fresh()->stock_quantity);
    }

    public function test_cancelling_a_food_bill_gives_the_ingredients_back_and_opens_the_order_again(): void
    {
        $order = $this->dineIn();
        $zinger = FoodOrders::addMenuItem($order, $this->zinger->id, 1, [$this->regular()]);
        [$sale] = FoodOrders::bill($order, [['quantities' => [$zinger->id => 1], 'payment_method' => 'cash']], $this->owner->id);

        CancelSale::handle($sale, $this->owner->id, 'Wrong payment');

        $this->assertSame(10.0, (float) $this->chicken->fresh()->stock_quantity);
        $this->assertSame(100.0, (float) $this->bun->fresh()->stock_quantity);
        $this->assertSame(FoodOrderStatus::Open, $order->fresh()->status);
        $this->assertNull($zinger->fresh()->sale_id);

        [$again] = FoodOrders::bill($order->fresh(), [['quantities' => [$zinger->id => 1], 'payment_method' => 'cash']], $this->owner->id);
        $this->assertSame(600.0, (float) $again->total);
    }

    public function test_a_food_bill_cant_be_edited_or_returned_only_cancelled(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $drink = FoodOrders::addProduct($order, $this->drink->id, 1);
        [$sale] = FoodOrders::bill($order, [['quantities' => [$drink->id => 1], 'payment_method' => 'cash']], $this->owner->id);

        try {
            \App\Actions\UpdateSale::handle($sale, [['product_id' => $this->drink->id, 'quantity' => 2, 'discount' => 0]], 0, null, $this->owner->id, '2026-11-10');
            $this->fail('A food bill was edited.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Cancel it and bill the order again', $e->errors()['lines'][0]);
        }

        try {
            \App\Actions\SaleReturns::create($sale, [['key' => 'x', 'quantity' => 1]], 'cash', null, 'Changed mind', $this->owner->id);
            $this->fail('A food bill took a return.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('food bill', $e->errors()['lines'][0]);
        }
    }

    public function test_cancelling_an_order_with_lines_in_the_kitchen_needs_a_reason(): void
    {
        $order = $this->dineIn();
        FoodOrders::addMenuItem($order, $this->fries->id, 1);
        FoodOrders::send($order);

        $this->expectException(ValidationException::class);
        FoodOrders::cancel($order->fresh(), '', $this->owner->id);
    }

    public function test_a_product_can_only_be_added_while_stock_holds_it(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        FoodOrders::addProduct($order, $this->drink->id, 20);

        $this->expectException(ValidationException::class);
        FoodOrders::addProduct($order, $this->drink->id, 5);
    }

    public function test_a_finished_item_cant_be_ordered(): void
    {
        \App\Actions\MenuItems::setAvailable($this->fries, false);

        try {
            FoodOrders::addMenuItem($this->dineIn(), $this->fries->id, 1);
            $this->fail('A finished item was ordered.');
        } catch (ValidationException $e) {
            $this->assertSame('Fries is marked as finished for today.', $e->errors()['menuItem'][0]);
        }
    }

    public function test_quantities_on_shares_are_whole_for_menu_items(): void
    {
        $order = $this->dineIn();
        $fries = FoodOrders::addMenuItem($order, $this->fries->id, 1);

        $this->expectException(ValidationException::class);
        FoodOrders::bill($order, [['quantities' => [$fries->id => 0.5], 'payment_method' => 'cash'], ['quantities' => [$fries->id => 0.5], 'payment_method' => 'cash']], $this->owner->id);
    }

    public function test_quantity_helper_reads_order_lines(): void
    {
        $order = $this->dineIn();
        FoodOrders::addMenuItem($order, $this->fries->id, 2);

        $this->assertSame(500.0, $order->fresh()->itemsTotal());
        $this->assertSame(2, Quantity::normalize(FoodOrderItem::sole()->quantity));
    }
}
