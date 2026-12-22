<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\LoyaltyPoints;
use App\Actions\SaleReturns;
use App\Actions\StartLedger;
use App\Actions\UpdateSale;
use App\Enums\LoyaltyEntryType;
use App\Enums\RetailTool;
use App\Enums\SalePaymentMethod;
use App\Ledger\ChartOfAccounts;
use App\Ledger\LedgerPoster;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\Sale;
use App\Models\Shop;
use App\Support\BatchExpiry;
use App\Support\MoneyFlow;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RetailCounterFixtures;
use Tests\TestCase;

/**
 * Loyalty points: earned on what a sale was paid for in money, used on later
 * sales at the shop's value per point, taken back pro rata on a return and in
 * full on a cancel (as far as the customer still has them), and expired.
 */
class LoyaltyPointsTest extends TestCase
{
    use RefreshDatabase, RetailCounterFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRetailShop();
    }

    protected function turnOn(array $rules = []): void
    {
        $this->shop->update($rules + [
            'loyalty_enabled' => true,
            'loyalty_rupees_per_point' => 100,
            'loyalty_point_value' => 1,
        ]);
    }

    protected function returnKurtas(Sale $sale, int $quantity): void
    {
        SaleReturns::create(
            $sale,
            ['p'.$this->kurta->id => ['quantity' => (string) $quantity]],
            'cash', null, null, $this->owner->id,
            refundTo: SaleReturns::REFUND_CASH,
        );
    }

    public function test_nothing_is_earned_until_the_owner_switches_it_on(): void
    {
        $this->sellKurtas($this->owner, 2, 4000, $this->customer->id);

        $this->assertSame(0, LoyaltyEntry::count());
        $this->assertFalse(LoyaltyPoints::activeFor($this->shop->fresh()));
    }

    public function test_a_sale_earns_a_point_per_rupees_set_and_a_walk_in_earns_none(): void
    {
        $this->turnOn(['loyalty_expiry_days' => 365]);

        $this->sellKurtas($this->owner, 2, 4000, $this->customer->id);
        $this->sellKurtas($this->owner, 1, 2000);

        $this->assertSame(40, LoyaltyPoints::balance($this->customer->id));
        $earn = LoyaltyEntry::sole();
        $this->assertSame(LoyaltyEntryType::Earn, $earn->type);
        $this->assertSame(now()->addDays(365)->toDateString(), $earn->expires_on->toDateString());
    }

    public function test_points_pay_part_of_a_sale_which_earns_only_on_the_money_part(): void
    {
        $this->turnOn();
        $this->sellKurtas($this->owner, 5, 10000, $this->customer->id);
        $this->assertSame(100, LoyaltyPoints::balance($this->customer->id));

        $sale = $this->sellKurtas($this->owner, 1, 1940, $this->customer->id, points: 60);

        $this->assertSame(0.0, $sale->fresh()->amountDue());
        $payment = $sale->payments()->where('payment_method', SalePaymentMethod::LoyaltyPoints->value)->sole();
        $this->assertSame(60.0, (float) $payment->amount);
        $this->assertSame(60, $payment->loyaltyPointsUsed());
        // 100 - 60 used + 19 earned on the Rs 1,940 paid in money.
        $this->assertSame(59, LoyaltyPoints::balance($this->customer->id));
        $this->assertSame(1, LoyaltyEntry::where('type', LoyaltyEntryType::Redeem->value)->sole()->draws()->count());

        // Points move no money.
        $received = (new MoneyFlow($this->shop->id))->movements()->where('amount', '>', 0)->sum('amount');
        $this->assertSame(11940.0, round((float) $received, 2));

        $refused = fn () => SalePaymentMethod::paymentAttributes('loyalty_points', null, $this->shop->id, 10);
        $this->assertThrows($refused, ValidationException::class);
    }

    public function test_using_points_is_refused_below_the_minimum_or_above_what_is_held(): void
    {
        $this->turnOn(['loyalty_min_redeem' => 50]);
        $this->sellKurtas($this->owner, 3, 6000, $this->customer->id);

        $this->assertThrows(fn () => $this->sellKurtas($this->owner, 1, 1960, $this->customer->id, points: 40), ValidationException::class, 'At least 50');
        $this->assertThrows(fn () => $this->sellKurtas($this->owner, 1, 1900, $this->customer->id, points: 100), ValidationException::class, 'Only 60');
        $this->assertThrows(fn () => $this->sellKurtas($this->owner, 1, 1950, null, points: 50), ValidationException::class, 'Choose the customer');
        $this->assertSame(60, LoyaltyPoints::balance($this->customer->id));
    }

    public function test_a_return_takes_back_pro_rata_but_only_what_is_left(): void
    {
        $this->turnOn();
        $sale = $this->sellKurtas($this->owner, 4, 8000, $this->customer->id);
        $this->assertSame(80, LoyaltyPoints::balance($this->customer->id));

        $this->returnKurtas($sale, 1);
        $this->assertSame(60, LoyaltyPoints::balance($this->customer->id));

        // 50 used on another sale: returning two more would take back 40, only 10 are left.
        $this->sellKurtas($this->owner, 1, 1950, $this->customer->id, points: 50);
        $this->assertSame(29, LoyaltyPoints::balance($this->customer->id));
        $this->returnKurtas($sale, 2);

        $takeBack = LoyaltyEntry::where('type', LoyaltyEntryType::TakeBack->value)->latest('id')->first();
        $this->assertSame(-40, $takeBack->sale_points);
        $this->assertSame(-29, $takeBack->points, 'only what the customer still had');
        $this->assertStringContainsString('11 points had already been used', $takeBack->note);
        $this->assertSame(0, LoyaltyPoints::balance($this->customer->id));
    }

    public function test_cancelling_a_sale_gives_back_points_used_and_takes_back_points_earned(): void
    {
        $this->turnOn();
        $this->sellKurtas($this->owner, 1, 2000, $this->customer->id);
        $sale = $this->sellKurtas($this->owner, 3, 5980, $this->customer->id, points: 20);
        $this->assertSame(59, LoyaltyPoints::balance($this->customer->id));

        CancelSale::handle($sale->fresh(), $this->owner->id, 'Wrong customer');

        $this->assertSame(20, LoyaltyPoints::balance($this->customer->id));
    }

    public function test_editing_a_sale_brings_its_points_in_step(): void
    {
        $this->turnOn();
        $sale = $this->sellKurtas($this->owner, 2, 4000, $this->customer->id);
        $other = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'phone' => '03111234567']);

        $line = [[
            'product_id' => $this->kurta->id, 'product_name' => 'Lawn Kurta', 'product_type' => 'accessory',
            'quantity' => 2, 'discount' => 0.0, 'custom_price' => null,
        ]];
        UpdateSale::handle($sale->fresh(), $line, 0, $other->id, $this->owner->id, now()->toDateString());

        $this->assertSame(0, LoyaltyPoints::balance($this->customer->id));
        $this->assertSame(40, LoyaltyPoints::balance($other->id), 'the same bill, now Bilal\'s');
    }

    public function test_points_past_their_expiry_are_written_off(): void
    {
        $this->turnOn(['loyalty_expiry_days' => 30]);
        $this->sellKurtas($this->owner, 1, 2000, $this->customer->id);

        LoyaltyEntry::query()->update(['expires_on' => CarbonImmutable::parse(BatchExpiry::today())->subDay()->toDateString()]);
        $this->assertSame(0, LoyaltyPoints::spendable($this->customer->id));

        $this->assertSame(1, LoyaltyPoints::expireDue());
        $this->assertSame(0, LoyaltyPoints::balance($this->customer->id));
        $this->assertSame(0, LoyaltyPoints::expireDue(), 'once');
    }

    public function test_the_register_uses_the_customers_points(): void
    {
        $this->turnOn();
        $this->sellKurtas($this->owner, 2, 4000, $this->customer->id);

        Livewire::test('sales.create')
            ->call('addToCart', $this->kurta->id)
            ->assertDontSeeHtml('data-loyalty-panel')
            ->set('customerId', (string) $this->customer->id)
            ->assertSeeHtml('data-loyalty-panel')
            ->set('usePoints', true)
            ->set('pointsToUse', '25')
            ->assertSeeHtml('data-loyalty-line')
            ->call('completeSale')
            ->assertHasNoErrors();

        $sale = Sale::latest('id')->first();
        $this->assertSame(0.0, $sale->amountDue());
        $this->assertSame(25.0, (float) $sale->payments()->where('payment_method', 'loyalty_points')->value('amount'));
        // 40 - 25 + 19 on the Rs 1,975 paid in cash.
        $this->assertSame(34, LoyaltyPoints::balance($this->customer->id));

        $this->get(route('customers.show', $this->customer))->assertOk()->assertSee('34 points');
        $this->get(route('sales.show', $sale))->assertOk()->assertSeeHtml('data-sale-loyalty');
    }

    public function test_the_owner_sets_the_rules_and_only_retail_shops_have_them(): void
    {
        Livewire::test('settings.shifts-loyalty')
            ->set('loyaltyEnabled', true)
            ->set('rupeesPerPoint', '200')
            ->set('pointValue', '2')
            ->set('expiryDays', '180')
            ->call('save')
            ->assertHasNoErrors();

        $shop = $this->shop->fresh();
        $this->assertTrue($shop->loyalty_enabled);
        $this->assertSame(200.0, (float) $shop->loyalty_rupees_per_point);
        $this->assertSame(180, $shop->loyalty_expiry_days);

        Livewire::actingAs($this->cashier)->test('settings.shifts-loyalty')->call('save')->assertForbidden();

        $wholesale = Shop::create(['name' => 'Bulk', 'business_category' => 'distributor']);
        $this->assertFalse($wholesale->usesTool(RetailTool::Loyalty));
        $this->assertFalse($wholesale->usesTool(RetailTool::CashShifts));
    }

    public function test_the_ledger_books_points_used_as_contra_income(): void
    {
        $this->turnOn();

        if ($this->shop->fresh()->ledger_started_at === null) {
            StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
        }

        DB::table('ledger_accounts')->where('shop_id', $this->shop->id)->where('code', ChartOfAccounts::LOYALTY_REDEEMED)->delete();

        $this->sellKurtas($this->owner, 2, 4000, $this->customer->id);
        $this->sellKurtas($this->owner, 1, 1970, $this->customer->id, points: 30);

        app(LedgerPoster::class)->drain();
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'), 'the ledger balances');

        $redeemed = (int) DB::table('ledger_lines')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_lines.ledger_account_id')
            ->where('ledger_lines.shop_id', $this->shop->id)
            ->where('ledger_accounts.code', ChartOfAccounts::LOYALTY_REDEEMED)
            ->sum('amount_paise');
        $this->assertSame(3000, $redeemed);
    }
}
