<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\MealPlanBilling;
use App\Actions\MealPlans;
use App\Enums\FoodTool;
use App\Enums\MealPlanStatus;
use App\Models\Customer;
use App\Models\MealPlan;
use App\Models\MealPlanBill;
use App\Models\MealPlanSkip;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * Tiffin plans and standing orders (App\Actions\MealPlans, MealPlanBilling):
 * per-delivery and fixed billing, skips, the day sheet, the screens and who
 * gets them. Today is Tuesday 10 Nov 2026 (FoodFixtures).
 */
class MealPlansTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected Customer $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('home_kitchen');
        $this->office = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Aslam', 'business_name' => 'Aslam Traders', 'phone' => '03001112223']);
    }

    /** Mon to Sat from Mon 9 Nov, billed weekly for what is delivered. */
    protected function weeklyPlan(array $lines = []): MealPlan
    {
        return MealPlans::save($this->shop, null, [
            'customer_id' => $this->office->id, 'name' => 'Lunch tiffin', 'weekdays' => [1, 2, 3, 4, 5, 6], 'cycle' => 'weekly',
            'pricing' => 'per_delivery', 'starts_on' => '2026-11-09',
        ], $lines ?: [
            ['source' => 'p:'.$this->drink->id, 'quantity' => '1'],
            ['source' => 'm:'.$this->zinger->id, 'quantity' => '1', 'weekday' => '1'],
            ['source' => 'm:'.$this->fries->id, 'quantity' => '2', 'weekday' => '5'],
            ['source' => '', 'name' => 'Lunch, chef\'s choice', 'quantity' => '1', 'unit_price' => '300'],
        ], $this->owner->id);
    }

    public function test_the_tool_is_for_home_kitchens_and_bakeries_only(): void
    {
        $this->assertTrue($this->shop->usesTool(FoodTool::MealPlans));
        $this->get('/meal-plans')->assertOk()->assertSee('Tiffin Plans');

        $bakery = Shop::create(['name' => 'Bakers', 'business_category' => 'bakery']);
        $this->actingAs(User::factory()->create(['shop_id' => $bakery->id, 'is_owner' => true]));
        $this->get('/meal-plans')->assertOk()->assertSee('Standing Orders');

        foreach (['restaurant', 'catering', 'kiryana'] as $category) {
            $other = Shop::create(['name' => 'Other '.$category, 'business_category' => $category]);
            $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
            $this->get('/meal-plans')->assertNotFound();
        }
    }

    public function test_a_week_is_billed_the_day_after_it_ends_for_what_was_delivered(): void
    {
        $plan = $this->weeklyPlan();
        $this->assertSame(1, MealPlans::skip($plan, '2026-11-11', null, 'Away', $this->owner->id));
        $this->assertSame(0, MealPlans::skip($plan, '2026-11-15', null, null, $this->owner->id), 'A Sunday isn\'t a delivery day.');

        $this->assertSame([], MealPlanBilling::duePeriods($plan, '2026-11-15'), 'Not before the week is over.');

        Carbon::setTestNow('2026-11-16 01:00:00');
        $this->assertSame(1, MealPlanBilling::billDue());
        $this->assertSame(0, MealPlanBilling::billDue(), 'Each week once.');

        $bill = MealPlanBill::sole();
        $this->assertSame(['2026-W46', 5, 1], [$bill->period, $bill->deliveries, $bill->skipped]);

        // 5 drinks at 100, 1 zinger at 600 (Monday), 2 fries at 250 (Friday), 5 lunches at 300.
        $sale = $bill->sale;
        $this->assertSame(500.0 + 600 + 500 + 1500, (float) $sale->subtotal);
        $this->assertSame($this->office->id, $sale->customer_id);
        $this->assertSame(0.0, $sale->amountPaid());
        $this->assertSame(19.0, (float) $this->drink->fresh()->stock_quantity, 'Its products leave stock when billed.');
        $this->assertEqualsWithDelta(9.85, (float) $this->chicken->fresh()->stock_quantity, 0.001, 'A menu item takes its recipe.');
        $this->assertStringContainsString('Week of 09 Nov 2026', $sale->items()->where('product_name', 'like', 'Lunch%')->value('product_name'));
    }

    public function test_a_fixed_price_is_billed_when_the_period_starts_and_in_part_for_a_part_month(): void
    {
        // Mon to Fri from Wed 11 Nov: 14 of November's 21 weekdays.
        $plan = MealPlans::save($this->shop, null, [
            'customer_id' => $this->office->id, 'name' => 'Office lunch', 'weekdays' => [1, 2, 3, 4, 5], 'cycle' => 'monthly',
            'pricing' => 'fixed', 'cycle_price' => '6000', 'starts_on' => '2026-11-11',
        ], [['source' => '', 'name' => 'Lunch', 'quantity' => '1', 'unit_price' => '0']], $this->owner->id);

        $sale = MealPlanBilling::billNow($plan, $this->owner->id);
        $this->assertSame(4000.0, (float) $sale->subtotal);
        $this->assertSame(1, $sale->items()->count());

        // A skip changes nothing billed at a fixed price, so it's allowed after the bill.
        $this->assertSame(1, MealPlans::skip($plan, '2026-11-12', null, null, $this->owner->id));

        Carbon::setTestNow('2026-12-01 01:00:00');
        $this->assertSame(1, MealPlanBilling::billDue());
        $this->assertSame(6000.0, (float) MealPlanBill::where('period', '2026-12')->sole()->sale->subtotal);
    }

    public function test_days_already_billed_for_what_was_delivered_cannot_be_skipped(): void
    {
        $plan = $this->weeklyPlan();
        Carbon::setTestNow('2026-11-17 09:00:00');
        MealPlanBilling::billNow($plan, $this->owner->id);

        $this->expectExceptionMessage('on a bill already');
        MealPlans::skip($plan, '2026-11-14', null, null, $this->owner->id);
    }

    public function test_a_cancelled_bill_is_not_billed_again_by_itself_but_can_be_by_hand(): void
    {
        $plan = $this->weeklyPlan();
        Carbon::setTestNow('2026-11-16 01:00:00');
        MealPlanBilling::billDue();
        $first = Sale::sole();
        CancelSale::handle($first, $this->owner->id, 'Wrong customer');

        $this->assertSame(0, MealPlanBilling::billDue());
        $again = MealPlanBilling::billAgain(MealPlanBill::sole(), $this->owner->id);
        $this->assertNotSame($first->id, $again->id);
        $this->assertSame($again->id, MealPlanBill::sole()->sale_id);
    }

    public function test_a_week_with_every_day_skipped_has_no_bill_and_an_ended_plan_bills_its_last_period(): void
    {
        $plan = $this->weeklyPlan();
        MealPlans::skip($plan, '2026-11-09', '2026-11-14', null, $this->owner->id);
        MealPlans::end($plan);
        $this->assertSame([MealPlanStatus::Ended, '2026-11-10'], [$plan->fresh()->status, $plan->fresh()->ends_on->toDateString()]);

        Carbon::setTestNow('2026-11-16 01:00:00');
        $this->assertSame(0, MealPlanBilling::billDue());
        $this->assertNull(MealPlanBill::sole()->sale_id);
        $this->assertSame(0, Sale::count());
    }

    public function test_bad_plans_are_refused(): void
    {
        $base = ['customer_id' => $this->office->id, 'name' => 'Tiffin', 'weekdays' => [1], 'cycle' => 'weekly', 'pricing' => 'per_delivery', 'starts_on' => '2026-11-09'];
        $line = [['source' => '', 'name' => 'Lunch', 'quantity' => '1', 'unit_price' => '300']];
        $cases = [
            'weekdays' => [['weekdays' => []] + $base, $line],
            'cycle_price' => [['pricing' => 'fixed'] + $base, $line],
            'starts_on' => [['starts_on' => '2026-09-01'] + $base, $line],
            'lines' => [$base, []],
            'lines.0.weekday' => [$base, [['weekday' => '3'] + $line[0]]],
            'lines.0.quantity' => [$base, [['quantity' => '1.5'] + $line[0]]],
        ];

        foreach ($cases as $key => [$data, $lines]) {
            try {
                MealPlans::save($this->shop, null, $data, $lines, $this->owner->id);
                $this->fail("{$key} should be refused.");
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey($key, $e->errors());
            }
        }
    }

    public function test_the_screens_add_a_plan_show_the_day_and_skip_it(): void
    {
        Livewire::test('meal-plans.index')->call('openForm')
            ->set('customerId', (string) $this->office->id)->set('name', 'Lunch tiffin')->set('weekdays', ['1', '2', '3'])
            ->set('cycle', 'monthly')->set('lines.0.source', 'p:'.$this->drink->id)
            ->assertSet('lines.0.name', 'Cold drink')->assertSet('lines.0.unit_price', '100')
            ->call('save')->assertHasNoErrors();
        $plan = MealPlan::sole();
        $this->assertSame([1, 2, 3], $plan->weekdays);

        Livewire::test('meal-plans.day', ['date' => '2026-11-10'])
            ->assertSee('Aslam Traders')->assertSee('1 × Cold drink')
            ->call('toggle', $plan->id, false);
        $this->assertSame('2026-11-10', MealPlanSkip::sole()->skip_on->toDateString());

        Livewire::test('meal-plans.day', ['date' => '2026-11-12'])->assertSee('Nothing that day');
        Livewire::test('meal-plans.index', ['tab' => 'plans'])->assertSee('Lunch tiffin')->assertSee('Mon, Tue, Wed');
        $this->get('/meal-plans?tab=plans')->assertOk()->assertSee('Lunch tiffin');
        $this->assertCount(1, MealPlanBilling::day(CarbonImmutable::parse('2026-11-11')));
    }
}
