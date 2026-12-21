<?php

namespace Tests\Feature;

use App\Actions\CancelExpense;
use App\Actions\CodDeposits;
use App\Actions\Franchises;
use App\Actions\ParcelDeliveries;
use App\Actions\ParcelHubs;
use App\Actions\UpdateExpense;
use App\Enums\ShopScreen;
use App\Models\Consignment;
use App\Models\Expense;
use App\Models\Franchise;
use App\Models\FranchiseEntry;
use App\Models\ShopAccount;
use App\Services\FranchiseStatementPdfService;
use App\Support\BatchExpiry;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Courier Network N2: Multan is run by its own owner, who earns a share and never holds COD. */
class CourierFranchiseTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private Franchise $franchise;

    private ShopAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNetwork();
        $this->franchise = Franchises::save($this->multan, ['owner_name' => 'Bilal', 'booking_percent' => 20, 'delivery_percent' => 25, 'delivery_fee' => 10]);
        $this->bank = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'HBL', 'provider_type' => 'Bank']);
    }

    private function refused(string $field, \Closure $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), json_encode($e->errors()));

            return;
        }

        $this->fail('Expected an error on '.$field.'.');
    }

    private function deliveredInMultan(array $data = []): Consignment
    {
        $parcel = $this->toMultan($data);
        ParcelHubs::arrive($parcel->fresh(), $this->multan->id, null);

        return $this->deliveredBy($this->rider('Multani '.uniqid(), ['branch_id' => $this->multan->id]), $parcel->fresh());
    }

    public function test_the_delivering_franchise_earns_its_share_and_loses_it_when_the_parcel_is_reopened(): void
    {
        $parcel = $this->deliveredInMultan();
        // Of the delivery charge and fuel: the COD fee stays the courier's.
        $charge = round((float) $parcel->charged_amount - (float) $parcel->cod_fee, 2);
        $this->assertSame([275.0, 30.0], [$charge, (float) $parcel->cod_fee]);
        $entry = FranchiseEntry::sole();
        $this->assertSame(['delivery', $charge, round($charge * 0.25 + 10, 2)], [$entry->type->value, (float) $entry->base_amount, (float) $entry->amount]);
        $this->assertSame((float) $entry->amount, $this->franchise->balance());

        ParcelDeliveries::undo($parcel, 'Wrong parcel', null);
        $this->assertTrue($entry->fresh()->isCancelled());
        $this->assertSame(0.0, $this->franchise->balance());

        // Delivered again, on new terms: earned again, once, at those.
        Franchises::save($this->multan, ['owner_name' => 'Bilal', 'delivery_percent' => 50]);
        $this->deliveredBy($this->rider('Again', ['branch_id' => $this->multan->id]), $parcel->fresh());
        $this->assertSame(round($charge * 0.5, 2), $this->franchise->balance());
    }

    public function test_a_branch_that_books_and_delivers_gets_both_parts_and_a_return_pays_the_booker_only(): void
    {
        $this->workingAt($this->multan);
        $both = $this->deliveredBy($this->rider('Local', ['branch_id' => $this->multan->id]), $this->toMultan());
        $charge = round((float) $both->delivery_charge + (float) $both->fuel_charge, 2);
        $this->assertSame(round(round($charge * 0.2, 2) + round($charge * 0.25 + 10, 2), 2), $this->franchise->balance());

        $returned = $this->toMultan();
        ParcelHubs::arrive($returned->fresh(), $this->multan->id, null);
        ParcelDeliveries::sendBack($returned->fresh(), 'Refused', null);
        $returned = ParcelDeliveries::handBack($returned->fresh(), 'Shipper', null);
        $entries = FranchiseEntry::where('consignment_id', $returned->id)->get();
        $this->assertSame([['booking', 137.5, 27.5]], $entries->map(fn ($entry) => [$entry->type->value, (float) $entry->base_amount, (float) $entry->amount])->all(), 'All of the return charge: it has no COD fee in it.');
    }

    public function test_a_walk_in_pays_no_cod_fee_so_the_share_is_of_all_they_paid(): void
    {
        $this->workingAt($this->multan);
        $parcel = $this->deliveredBy($this->rider('Local', ['branch_id' => $this->multan->id]), $this->book($this->walkInData(['city_id' => $this->city('Multan')->id])));
        $this->assertSame((float) $parcel->charged_amount, (float) FranchiseEntry::where('type', 'booking')->sole()->base_amount);
    }

    public function test_nothing_is_earned_by_own_branches_or_outside_the_terms_dates(): void
    {
        $this->deliveredBy($this->rider('Lahori'), $this->book());
        $this->assertSame(0, FranchiseEntry::count());

        Franchises::end($this->franchise);
        $this->travel(1)->days();
        $this->deliveredInMultan();
        $this->assertSame(0, FranchiseEntry::count());
        $this->assertNull(Franchises::runningAt($this->shop->id, $this->multan->id));
    }

    public function test_a_franchise_never_holds_cod(): void
    {
        $rider = $this->rider('Multani', ['branch_id' => $this->multan->id]);
        $parcel = $this->toMultan();
        ParcelHubs::arrive($parcel->fresh(), $this->multan->id, null);
        $parcel = $this->deliveredBy($rider, $parcel->fresh());
        $drawer = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Multan drawer', 'provider_type' => 'Cash', 'branch_id' => $this->multan->id]);

        $this->refused('paidFrom', fn () => CodDeposits::take($rider, [$parcel->id], ['counted' => 3000], ['cash', null], null));
        $this->refused('paidFrom', fn () => CodDeposits::take($rider, [$parcel->id], ['counted' => 3000], ['account', $drawer->id], null));
        $deposit = CodDeposits::take($rider, [$parcel->id], ['counted' => 3000], ['account', $this->bank->id], null);
        $this->assertTrue((bool) $deposit->at_head_office);

        // Handed over at the counter: the same.
        $counter = $this->toMultan();
        ParcelHubs::arrive($counter->fresh(), $this->multan->id, null);
        $this->refused('paidFrom', fn () => ParcelDeliveries::collect($counter->fresh(), 'Someone', ['cash', null], null));
        ParcelDeliveries::collect($counter->fresh(), 'Someone', ['account', $this->bank->id], null);

        // An ordinary branch still takes cash.
        $karachi = $this->rider('Karachiite', ['branch_id' => $this->karachi->id]);
        $theirs = $this->book(['city_id' => $this->city('Karachi')->id]);
        ParcelHubs::arrive($theirs->fresh(), $this->karachi->id, null);
        $theirs = $this->deliveredBy($karachi, $theirs->fresh());
        CodDeposits::take($karachi, [$theirs->id], ['counted' => 3000], ['cash', null], null);
    }

    public function test_head_office_pays_the_share_as_an_expense_that_only_changes_here(): void
    {
        $this->deliveredInMultan();
        $owed = $this->franchise->balance();
        $today = BatchExpiry::today();
        $spent = fn () => round((float) collect((new MoneyFlow($this->shop->id))->movements($today, $today))->where('kind', 'expense')->sum('amount'), 2);
        $this->refused('amount', fn () => Franchises::pay($this->franchise, ['amount' => $owed + 1], ['cash', null], null));
        $this->refused('paidFrom', fn () => Franchises::pay($this->franchise, ['amount' => $owed], [null, null], null));

        $payment = Franchises::pay($this->franchise, ['amount' => $owed], ['account', $this->bank->id], null);
        $expense = Expense::sole();
        $this->assertSame([$owed, $this->franchise->id, $this->lahore->id, $this->bank->id], [(float) $expense->amount, $expense->franchise_id, $expense->branch_id, $expense->shop_account_id]);
        $this->assertSame(0.0, $this->franchise->balance());
        $this->refused('cancelReason', fn () => CancelExpense::handle($expense, null));
        $this->refused('editAmount', fn () => UpdateExpense::handle($expense, 'x', 1, $today, null));
        $this->get(route('expenses.index'))->assertOk()->assertSee('From Franchises');

        Franchises::cancelEntry($payment, null);
        $this->assertSame($owed, $this->franchise->balance());
        $this->assertTrue($expense->fresh()->isCancelled());
        $this->refused('entry', fn () => Franchises::cancelEntry(FranchiseEntry::where('type', 'delivery')->sole(), null));
    }

    public function test_terms_are_checked(): void
    {
        $this->refused('branch_id', fn () => Franchises::save($this->lahore, ['owner_name' => 'X', 'booking_percent' => 5]));
        $this->refused('owner_name', fn () => Franchises::save($this->karachi, ['booking_percent' => 5]));
        $this->refused('booking_percent', fn () => Franchises::save($this->karachi, ['owner_name' => 'X']));
        $this->refused('booking_percent', fn () => Franchises::save($this->karachi, ['owner_name' => 'X', 'booking_percent' => 101]));
        $this->refused('delivery_percent', fn () => Franchises::save($this->karachi, ['owner_name' => 'X', 'booking_percent' => 60, 'delivery_percent' => 50]));
        $this->assertSame(1, Franchise::count());
    }

    public function test_head_office_runs_the_screens_and_a_franchise_only_sees_its_own_account(): void
    {
        $this->deliveredInMultan();
        Volt::test('franchises.index')->assertSee('Bilal')->call('edit')->call('save')->assertHasErrors('form.branch_id')
            ->set('form.branch_id', (string) $this->karachi->id)->set('form.owner_name', 'Sana')->set('form.booking_percent', '15')->call('save')->assertHasNoErrors()->assertSee('15% for booking, nothing for delivering');
        $karachi = Franchise::where('branch_id', $this->karachi->id)->sole();
        $page = Volt::test('franchises.show', ['franchise' => $this->franchise])->assertSee('Delivery share')->call('print')->assertFileDownloaded();
        $page->call('open', 'franchise-pay')->set('amount', '0')->call('pay')->assertHasErrors('amount')->set('amount', '5')->set('paidFrom', 'cash')->call('pay')->assertHasNoErrors()
            ->call('open', 'franchise-adjust')->set('amount', '-20')->call('adjust')->assertHasErrors('note')->set('note', 'Tape rolls')->call('adjust')->assertHasNoErrors()->assertSee('Tape rolls');
        $this->assertStringStartsWith('%PDF', app(FranchiseStatementPdfService::class)->render($this->franchise, BatchExpiry::today(), BatchExpiry::today()));

        $this->actingAs($this->branchStaff($this->multan, ['franchises']));
        $this->get(route('franchises.index'))->assertOk()->assertSee('Bilal')->assertDontSee('Sana')->assertDontSee('data-franchise-form', false);
        $this->get(route('franchises.show', $karachi))->assertNotFound();
        $this->get(route('franchises.show', $this->franchise))->assertOk()->assertSee('Owed to you now')->assertDontSee('data-franchise-pay', false);
        Volt::test('franchises.show', ['franchise' => $this->franchise])->set('amount', '5')->call('pay')->assertHasErrors('amount');
        Volt::test('franchises.index')->call('edit', $this->franchise->id)->set('form.booking_percent', '90')->call('save')->assertHasErrors('form.branch_id');
        $this->assertSame('20.00', $this->franchise->fresh()->booking_percent);
    }

    public function test_the_cod_screen_offers_a_franchise_no_cash(): void
    {
        $rider = $this->rider('Multani', ['branch_id' => $this->multan->id]);
        $parcel = $this->toMultan();
        ParcelHubs::arrive($parcel->fresh(), $this->multan->id, null);
        $this->deliveredBy($rider, $parcel->fresh());
        Volt::test('cod.index')->call('openTake', $rider->id)->assertSet('paidFrom', (string) $this->bank->id)->assertSee('is a franchise')
            ->set('counted', '3000')->call('take')->assertHasNoErrors();
    }

    public function test_only_a_network_with_the_tool_and_a_permission_opens_it(): void
    {
        $this->assertContains(ShopScreen::Franchises, ShopScreen::grouped($this->shop)['Courier']);
        $this->actingAs($this->branchStaff($this->multan, ['parcels']))->get(route('franchises.index'))->assertForbidden();
        $this->shop->update(['business_category' => 'local_courier']);
        $this->actingAs($this->owner->fresh())->get(route('franchises.index'))->assertNotFound();
        $this->assertNotContains(ShopScreen::Franchises, ShopScreen::grouped($this->shop->fresh())['Courier']);
    }
}
