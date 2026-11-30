<?php

namespace Tests\Feature;

use App\Actions\CakeOrders;
use App\Actions\CancelSale;
use App\Actions\FoodOrders;
use App\Actions\FoodSetup;
use App\Actions\Payroll;
use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\RiderDeliveries;
use App\Actions\StartLedger;
use App\Enums\RecipeOwner;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Customer;
use App\Models\LedgerAccount;
use App\Models\Payslip;
use App\Models\Product;
use App\Models\Shipment;
use App\ReportQueries\LedgerHealthReport;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * The Food group in the double-entry ledger and the money screens: service
 * charge income, sales tax held, tips held and paid on payroll, recipe cost
 * leaving Inventory exactly, production, riders' cash, and every health
 * check passing.
 */
class FoodLedgerTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
        $this->shop->forceFill(['payroll_enabled' => true, 'business_addons' => ['bakery']])->saveQuietly();

        // Already started under LEDGER_FORCE_ON.
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop->fresh());
        }

        FoodSetup::saveSettings($this->shop->fresh(), ['food_dine_in' => true, 'food_tips_enabled' => true, 'food_tax_enabled' => true, 'food_tax_cash_rate' => 16, 'food_tax_card_rate' => 8, 'food_service_charge_percent' => 10, 'food_service_charge_types' => ['dine_in']]);
        $this->shop->refresh();
    }

    protected function balance(string $code): float
    {
        $id = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id');

        return $id === null ? 0.0 : round(DB::table('ledger_lines')->where('ledger_account_id', $id)->sum('amount_paise') / 100, 2);
    }

    protected function drain(): void
    {
        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));
        $this->actingAs($user);
    }

    public function test_every_food_money_path_posts_balances_and_passes_the_health_checks(): void
    {
        // Dine-in, 2 Zingers and a drink, paid by card: 1,300 + 130 service charge + 8% tax 114.40 + a 100 tip.
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id, 'waiter_id' => $this->bilal->id], $this->owner->id);
        $zinger = FoodOrders::addMenuItem($order, $this->zinger->id, 2, $this->optionIds('Regular'));
        $drink = FoodOrders::addProduct($order, $this->drink->id, 1);
        [$dine] = FoodOrders::bill($order, [['quantities' => [$zinger->id => 2, $drink->id => 1], 'tip' => 100, 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id]], $this->owner->id);

        // Delivery, a deal, cash with the rider: 1,000 + 16% tax 160 + 150 delivery.
        $delivery = FoodOrders::open($this->shop, ['order_type' => 'delivery', 'delivery_name' => 'Hina', 'delivery_phone' => '03001234567', 'delivery_address' => 'House 4, Street 9, DHA', 'delivery_charge' => 150], $this->owner->id);
        $deal = FoodOrders::addMenuItem($delivery, $this->deal->id, 1);
        [$out] = FoodOrders::bill($delivery, [['quantities' => [$deal->id => 1], 'payment_method' => null]], $this->owner->id);
        $shipment = RiderDeliveries::dispatch($out, $this->asif->id, $this->owner->id);
        RiderDeliveries::delivered($shipment);
        RiderDeliveries::settle($this->shop, $this->asif->id, [$shipment->id], $this->owner->id);

        // A bill cancelled: nothing of it stays.
        $cancelled = FoodOrders::open($this->shop, ['order_type' => 'takeaway'], $this->owner->id);
        $fries = FoodOrders::addMenuItem($cancelled, $this->fries->id, 1);
        [$gone] = FoodOrders::bill($cancelled, [['quantities' => [$fries->id => 1], 'payment_method' => 'cash']], $this->owner->id);
        CancelSale::handle($gone, $this->owner->id, 'Mistake');

        // Bakery production and a cake with an advance.
        $cake = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Tea cake', 'price' => 300, 'cost_price' => 0, 'stock_quantity' => 0, 'details' => ['category' => 'Bakery']]);
        Recipes::save($this->shop->id, RecipeOwner::Product, $cake->id, [['product_id' => $this->cheese->id, 'quantity' => 0.033], ['product_id' => $this->bun->id, 'quantity' => 1]]);
        ProductionRuns::record($this->shop->id, $cake->id, 7, '2026-11-10', '2026-11-14', null, $this->owner->id);
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Ayesha', 'phone' => '03001112223']);
        $cakeOrder = CakeOrders::book($this->shop, ['customer_id' => $customer->id, 'size' => '2 pound', 'flavour' => 'Chocolate', 'pickup_at' => '2026-11-11 17:00', 'price' => 2000, 'deposit' => 500], $this->owner->id);
        CakeOrders::collect($cakeOrder, 'cash', null, null, $this->owner->id);

        // Tips paid on Bilal's payslip.
        Payroll::generate($this->shop->id, '2026-11', null, $this->owner->id);
        Payroll::pay(Payslip::where('employee_id', $this->bilal->id)->firstOrFail(), '2026-11-30', null, $this->owner->id);

        $this->drain();

        $this->assertSame(-130.0, $this->balance(Chart::SERVICE_CHARGE_INCOME));
        // 8% of 1,430 = 114.40; 16% of 1,000 = 160; 16% of the 2,000 cake (paid in cash) = 320.
        $this->assertSame(-594.4, $this->balance(Chart::SALES_TAX_PAYABLE));
        $this->assertSame(0.0, $this->balance(Chart::TIPS_PAYABLE), 'The tip was held, then paid on the payslip.');
        $this->assertSame(0.0, $this->balance(Chart::COURIER_CLEARING), 'The rider handed the cash in.');
        $this->assertSame(0.0, $this->balance(Chart::CUSTOMER_DEPOSITS), 'The cake advance was spent on its bill.');
        $this->assertSame(-150.0, $this->balance(Chart::DELIVERY_INCOME));

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));

        // The cash flow counts the rider's hand-in once, on its day.
        $flow = (new MoneyFlow($this->shop->id))->movements('2026-11-10', '2026-11-10');
        $handedIn = $flow->filter(fn (array $row) => str_starts_with($row['label'], 'Rider cash handed in'));
        $this->assertSame([1310.0], $handedIn->pluck('amount')->all());
    }

    public function test_a_shop_without_food_bills_gets_none_of_the_food_accounts(): void
    {
        $this->drain();

        $codes = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->pluck('code')->all();

        foreach ([Chart::SALES_TAX_PAYABLE, Chart::TIPS_PAYABLE, Chart::SERVICE_CHARGE_INCOME] as $code) {
            $this->assertNotContains($code, $codes);
        }
    }

    public function test_a_returned_delivery_goes_back_to_the_customers_dues(): void
    {
        $customer = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Hina', 'phone' => '03001234567']);
        $delivery = FoodOrders::open($this->shop, ['order_type' => 'delivery', 'customer_id' => $customer->id, 'delivery_phone' => '03001234567', 'delivery_address' => 'House 4, Street 9, DHA'], $this->owner->id);
        $fries = FoodOrders::addMenuItem($delivery, $this->fries->id, 1);
        [$sale] = FoodOrders::bill($delivery, [['quantities' => [$fries->id => 1], 'payment_method' => null]], $this->owner->id);
        $shipment = RiderDeliveries::dispatch($sale, $this->asif->id, $this->owner->id);

        $this->assertFalse(\App\Models\Sale::whereKey($sale->id)->owedByCustomer()->exists(), 'The rider holds it.');

        RiderDeliveries::returned($shipment);
        $this->assertTrue(\App\Models\Sale::whereKey($sale->id)->owedByCustomer()->exists());
        $this->assertSame(290.0, $sale->fresh()->amountDue());
        $this->assertSame(0, Shipment::where('rider_id', $this->asif->id)->whereNull('courier_settlement_id')->where('cod_tracked', true)->count());
    }
}
