<?php

namespace Tests\Feature;

use App\Actions\CashShifts;
use App\Actions\MoneyEntries;
use App\Actions\RecordSalePayment;
use App\Enums\CashShiftStatus;
use App\Models\CashShift;
use App\Models\MoneyEntry;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Models\User;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\RetailCounterFixtures;
use Tests\TestCase;

/**
 * Cashier shifts: a float when opened, what should be there worked out from
 * the money that cashier recorded into that cash while it was open, and a
 * count when closed whose difference is booked into Cash & Balances.
 */
class CashShiftsTest extends TestCase
{
    use RefreshDatabase, RetailCounterFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRetailShop();
    }

    protected function cashBucket(): string
    {
        return 'cash:'.$this->shop->mainBranch->id;
    }

    protected function openShift(User $user, float $float = 5000): CashShift
    {
        $this->actingAs($user);

        return CashShifts::open($user, $this->cashBucket(), $float);
    }

    public function test_expected_is_the_float_plus_only_this_cashiers_cash_while_open(): void
    {
        // Before the shift: not counted.
        $this->sellKurtas($this->cashier, 1, 2000);
        $this->travel(5)->minutes();

        $shift = $this->openShift($this->cashier);
        $this->travel(5)->minutes();

        $this->sellKurtas($this->cashier, 2, 4000);
        // Into an account, not the drawer: not counted.
        $bank = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'bank']);
        $this->sellKurtas($this->cashier, 1, 2000, null, 'account', accountId: $bank->id);
        // Someone else's sale into the same cash: theirs, not this shift's.
        $this->sellKurtas($this->owner, 1, 2000);

        $summary = CashShifts::summary($shift->fresh());

        $this->assertSame(4000.0, $summary['in']);
        $this->assertSame(0.0, $summary['out']);
        $this->assertSame(9000.0, $summary['expected']);
    }

    public function test_a_later_payment_on_an_old_sale_counts_for_whoever_takes_it(): void
    {
        $this->actingAs($this->owner);
        $sale = $this->sellKurtas($this->owner, 1, 0, $this->customer->id);
        $this->travel(5)->minutes();

        $shift = $this->openShift($this->cashier, 1000);
        $this->travel(1)->minutes();
        RecordSalePayment::handle($sale, 1500, $this->cashier->id, 'cash', null);

        $this->assertSame(2500.0, CashShifts::summary($shift->fresh())['expected']);
    }

    public function test_closing_short_books_the_difference_into_cash_and_balances(): void
    {
        $shift = $this->openShift($this->cashier, 5000);
        $this->travel(1)->minutes();
        $this->sellKurtas($this->cashier, 1, 2000);
        $before = (new MoneyFlow($this->shop->id))->balanceOf($this->cashBucket(), MoneyFlow::today());

        $closed = CashShifts::close($shift, 6500, 'Rs 500 missing', $this->cashier->id);

        $this->assertSame(CashShiftStatus::Closed, $closed->status);
        $this->assertSame(7000.0, (float) $closed->expected);
        $this->assertSame(-500.0, (float) $closed->difference);
        $entry = MoneyEntry::findOrFail($closed->money_entry_id);
        $this->assertSame(MoneyEntry::SHIFT, $entry->kind);
        $this->assertSame(round($before - 500, 2), (new MoneyFlow($this->shop->id))->balanceOf($this->cashBucket(), MoneyFlow::today()));
    }

    public function test_a_matching_count_books_nothing(): void
    {
        $shift = $this->openShift($this->cashier, 3000);

        $closed = CashShifts::close($shift, 3000, null, $this->cashier->id);

        $this->assertSame(0.0, (float) $closed->difference);
        $this->assertNull($closed->money_entry_id);
        $this->assertSame(0, MoneyEntry::where('kind', MoneyEntry::SHIFT)->count());
    }

    public function test_one_open_shift_per_cashier(): void
    {
        $this->openShift($this->cashier);

        $this->expectException(ValidationException::class);
        CashShifts::open($this->cashier, $this->cashBucket(), 100);
    }

    public function test_reopening_takes_the_correction_back_out(): void
    {
        $shift = CashShifts::close($this->openShift($this->cashier, 1000), 800, null, $this->cashier->id);
        $entry = MoneyEntry::findOrFail($shift->money_entry_id);

        // Not from Moves & counts: only by reopening the shift.
        try {
            MoneyEntries::cancel($entry, $this->owner->id);
            $this->fail('A shift correction was cancelled on its own.');
        } catch (ValidationException) {
        }

        $reopened = CashShifts::reopen($shift, $this->owner->id, 'Counted the wrong drawer');

        $this->assertTrue($reopened->isOpen());
        $this->assertNull($reopened->difference);
        $this->assertTrue(MoneyEntry::withoutGlobalScopes()->findOrFail($entry->id)->isCancelled());
    }

    public function test_the_register_waits_for_a_shift_only_where_the_owner_asks(): void
    {
        $this->actingAs($this->cashier);
        $register = fn () => Livewire::test('sales.create')->call('addToCart', $this->kurta->id)->call('completeSale');

        $register()->assertHasNoErrors('shift');

        $this->shop->update(['cash_shifts_required' => true]);
        $this->cashier->refresh();
        $register()->assertHasErrors('shift');

        CashShifts::open($this->cashier, $this->cashBucket(), 0);
        $register()->assertHasNoErrors('shift');
    }

    public function test_the_cashier_opens_and_closes_on_my_shift(): void
    {
        $this->actingAs($this->cashier);

        $this->get(route('cash-shifts.index'))->assertOk()->assertSee('Open a shift');

        Livewire::test('cash-shifts.index')->set('openingFloat', '2000')->call('open')->assertHasNoErrors();
        $this->travel(1)->minutes();
        $this->sellKurtas($this->cashier, 1, 2000);

        $this->get(route('cash-shifts.index'))->assertOk()->assertSee('Should be there')->assertSee('Rs 4,000.00');

        Livewire::test('cash-shifts.index')->set('countedAmount', '4000')->call('close')->assertHasNoErrors();
        $this->assertSame(CashShiftStatus::Closed, CashShift::sole()->status);
        $this->get(route('cash-shifts.index'))->assertSee('Matched');
    }

    public function test_the_owner_sees_every_shift_and_closes_one_left_open(): void
    {
        $shift = $this->openShift($this->cashier, 1000);
        $this->actingAs($this->owner);

        $this->get(route('cash-balances.index', ['tab' => 'shifts']))->assertOk()->assertSee($shift->number());

        Livewire::test('cash-balances.shifts')
            ->call('openClose', $shift->id)
            ->set('countedAmount', '1200')
            ->call('closeShift')
            ->assertHasNoErrors();

        $this->assertSame(200.0, (float) $shift->fresh()->difference);
    }

    public function test_shifts_are_a_retail_tool(): void
    {
        $wholesale = Shop::create(['name' => 'Bulk', 'business_category' => 'distributor']);
        $this->actingAs(User::factory()->create(['shop_id' => $wholesale->id, 'is_owner' => true]));

        $this->get(route('cash-shifts.index'))->assertNotFound();
        $this->get(route('cash-balances.index', ['tab' => 'shifts']))->assertOk()->assertDontSee('data-shifts-tab', false);
    }
}
