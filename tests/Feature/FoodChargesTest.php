<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\FoodOrders;
use App\Actions\FoodSetup;
use App\Actions\Payroll;
use App\Enums\LimitKey;
use App\Models\FoodOrder;
use App\Models\Payslip;
use App\Models\Shop;
use App\Services\Billing\Entitlements;
use App\Support\FoodCharges;
use App\Support\Tips;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/** The food bill's own charges: service charge per order type, the shop's tax rates (cash vs card, inclusive or on top), tips on payroll, and the monthly sales limit. */
class FoodChargesTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
    }

    protected function settings(array $settings): void
    {
        FoodSetup::saveSettings($this->shop->fresh(), $settings + ['food_dine_in' => true, 'food_tips_enabled' => true]);
        $this->shop->refresh();
    }

    /** A Rs 1,000 order of two Regular Zingers less nothing, of the given type, waited on by Bilal. */
    protected function order(string $type = 'dine_in'): array
    {
        $order = FoodOrders::open($this->shop, ['order_type' => $type, 'dining_table_id' => $type === 'dine_in' ? $this->t1->id : null, 'waiter_id' => $this->bilal->id, 'delivery_phone' => '03001234567', 'delivery_address' => 'House 4, Street 9, DHA'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 4);

        return [$order, $line];
    }

    public function test_a_shop_with_nothing_set_bills_the_items_only(): void
    {
        [$order, $line] = $this->order();
        [$sale] = FoodOrders::bill($order, [['quantities' => [$line->id => 4], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame(1000.0, (float) $sale->total);
        $this->assertSame([0.0, 0.0, 0.0, null], [(float) $sale->service_charge, (float) $sale->tax_amount, (float) $sale->tip_amount, $sale->tax_rate]);
    }

    public function test_the_service_charge_applies_only_to_the_order_types_ticked(): void
    {
        $this->settings(['food_service_charge_percent' => 10, 'food_service_charge_types' => ['dine_in']]);

        [$dine, $dineLine] = $this->order('dine_in');
        [$take, $takeLine] = $this->order('takeaway');
        [$a] = FoodOrders::bill($dine, [['quantities' => [$dineLine->id => 4], 'payment_method' => 'cash']], $this->owner->id);
        [$b] = FoodOrders::bill($take, [['quantities' => [$takeLine->id => 4], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame([100.0, 1100.0], [(float) $a->service_charge, (float) $a->total]);
        $this->assertSame([0.0, 1000.0], [(float) $b->service_charge, (float) $b->total]);
    }

    public function test_tax_on_top_uses_the_cash_or_the_card_rate_by_how_the_share_is_paid(): void
    {
        $this->settings(['food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_service_charge_percent' => 10, 'food_service_charge_types' => ['dine_in']]);
        [$order, $line] = $this->order();

        $sales = FoodOrders::bill($order, [
            ['quantities' => [$line->id => 2], 'payment_method' => 'cash'],
            ['quantities' => [$line->id => 2], 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id],
        ], $this->owner->id);

        // Each share: 500 + 50 service charge; tax on 550.
        $this->assertSame([16.0, 88.0, 638.0], [(float) $sales[0]->tax_rate, (float) $sales[0]->tax_amount, (float) $sales[0]->total]);
        $this->assertSame([8.0, 44.0, 594.0], [(float) $sales[1]->tax_rate, (float) $sales[1]->tax_amount, (float) $sales[1]->total]);
    }

    public function test_tax_inside_the_prices_is_worked_out_of_them_and_adds_nothing(): void
    {
        $this->settings(['food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_tax_inclusive' => true]);
        [$order, $line] = $this->order('takeaway');
        [$sale] = FoodOrders::bill($order, [['quantities' => [$line->id => 4], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame([1000.0, 137.93, true], [(float) $sale->total, (float) $sale->tax_amount, (bool) $sale->tax_inclusive]);
    }

    public function test_the_preview_and_the_bill_agree(): void
    {
        $this->settings(['food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_service_charge_percent' => 5, 'food_service_charge_types' => ['dine_in']]);
        [$order, $line] = $this->order();
        $preview = FoodOrders::preview($order, [$line->id => 4], 100, 50, 'account', $this->meezan->id, false);
        [$sale] = FoodOrders::bill($order, [['quantities' => [$line->id => 4], 'discount' => 100, 'tip' => 50, 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id]], $this->owner->id);

        $this->assertSame($preview['total'], (float) $sale->total);
        $this->assertSame($preview['tax_amount'], (float) $sale->tax_amount);
        $this->assertSame($preview['service_charge'], (float) $sale->service_charge);
    }

    public function test_a_non_food_shop_never_gets_food_charges(): void
    {
        $kiryana = Shop::create(['name' => 'Corner store', 'business_category' => 'kiryana', 'food_tax_enabled' => true, 'food_tax_cash_rate' => 16]);

        $this->assertSame(['service_charge' => 0.0, 'tax_amount' => 0.0, 'tax_rate' => null, 'tax_inclusive' => false, 'added' => 0.0], FoodCharges::compute($kiryana, 'dine_in', 1000, 'cash', null));
    }

    public function test_settings_are_checked(): void
    {
        try {
            $this->settings(['food_service_charge_percent' => 10, 'food_service_charge_types' => []]);
            $this->fail('A service charge with no order type saved.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('serviceChargeTypes', $e->errors());
        }

        try {
            $this->settings(['food_tax_enabled' => true, 'food_tax_cash_rate' => 0, 'food_tax_card_rate' => 0]);
            $this->fail('Tax on with no rates saved.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('taxCashRate', $e->errors());
        }
    }

    public function test_a_tip_is_the_waiters_and_needs_one(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 1);

        try {
            FoodOrders::bill($order, [['quantities' => [$line->id => 1], 'tip' => 50, 'payment_method' => 'cash']], $this->owner->id);
            $this->fail('A tip with nobody to give it to.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('the tip is theirs', $e->errors()['shares.0.tip'][0]);
        }

        FoodOrders::update($order, ['waiter_id' => $this->bilal->id]);
        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [$line->id => 1], 'tip' => 50, 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame([300.0, 50.0, $this->bilal->id], [(float) $sale->total, (float) $sale->tip_amount, $sale->tip_employee_id]);
    }

    public function test_tips_are_paid_on_the_payslip_and_a_later_cancel_comes_off_the_next_one(): void
    {
        $this->shop->forceFill(['payroll_enabled' => true])->saveQuietly();
        [$order, $line] = $this->order();
        [$sale] = FoodOrders::bill($order, [['quantities' => [$line->id => 4], 'tip' => 150, 'payment_method' => 'cash']], $this->owner->id);

        Payroll::generate($this->shop->id, '2026-11', null, $this->owner->id);
        $payslip = Payslip::where('employee_id', $this->bilal->id)->firstOrFail();

        $this->assertSame(150.0, (float) $payslip->tips_paid);
        $this->assertSame(['Tips Nov 2026' => 150.0], $payslip->lines()->where('label', 'like', 'Tips%')->pluck('amount', 'label')->map(fn ($a) => (float) $a)->all());

        Payroll::pay($payslip, '2026-11-30', null, $this->owner->id);
        CancelSale::handle($sale, $this->owner->id, 'Mistake');

        $this->assertSame(-150.0, (new Tips)->adjustmentDue($this->shop->id, $this->bilal->id));
    }

    public function test_food_bills_dont_count_towards_the_monthly_sales_limit(): void
    {
        [$order, $line] = $this->order();
        FoodOrders::bill($order, [['quantities' => [$line->id => 4], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame(0, app(Entitlements::class)->usage($this->shop->fresh(), LimitKey::SalesPerMonth));
    }

    public function test_tips_switched_off_refuse_a_tip(): void
    {
        $this->settings(['food_tips_enabled' => false]);
        [$order, $line] = $this->order();

        $this->expectException(ValidationException::class);
        FoodOrders::bill(FoodOrder::find($order->id), [['quantities' => [$line->id => 4], 'tip' => 10, 'payment_method' => 'cash']], $this->owner->id);
    }
}
