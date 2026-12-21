<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\CodDeposits;
use App\Actions\Consignments;
use App\Actions\CourierSettings;
use App\Actions\OwnerMoney;
use App\Actions\ParcelDeliveries;
use App\Actions\Payroll;
use App\Actions\RunSheets;
use App\Actions\ShipperPayouts;
use App\Actions\StartLedger;
use App\Enums\AdvanceType;
use App\Enums\ConsignmentStatus as Status;
use App\Enums\SalePaymentMethod;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\CodDeposit;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\EmployeeAdvance;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\LedgerOutbox;
use App\Models\Role;
use App\Models\Sale;
use App\Models\ShipperPayout;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Models\User;
use App\Models\WithholdingPayment;
use App\ReportQueries\LedgerHealthReport;
use App\Services\ShipperPayoutPdfService;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** The cash a courier holds for its shippers: from the rider, short or not, to the shipper, less tax and charges, and every rupee of it in Cash & Balances and the ledger. */
class CourierCodTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    private const CASH = ['cash', null];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpCourier();
    }

    private function refused(string $key, \Closure $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return $e->errors()[$key][0];
        }

        $this->fail("Expected {$key} to be refused.");
    }

    /** A parcel this rider delivered. */
    private function delivered(CourierRider $rider, array $data = []): Consignment
    {
        $parcel = $this->book($this->parcelData($data));
        RunSheets::dispatch($rider, [$parcel->id], null);

        return ParcelDeliveries::deliver($parcel->fresh(), 'Someone', null, null, null, byRider: false);
    }

    private function returned(): Consignment
    {
        $parcel = $this->book();
        Consignments::receive($parcel, null);

        return ParcelDeliveries::handBack(ParcelDeliveries::sendBack($parcel->fresh(), null, null), 'Ali', null);
    }

    private function hand(CourierRider $rider, array $parcels, mixed $counted, array $into = self::CASH): CodDeposit
    {
        return CodDeposits::take($rider, collect($parcels)->pluck('id')->all(), ['counted' => $counted], $into, $this->owner->id);
    }

    private function pay(array $parcels, array $from = self::CASH, ?Customer $shipper = null): ShipperPayout
    {
        return ShipperPayouts::pay($shipper ?? $this->shipper, collect($parcels)->pluck('id')->all(), [], $from, $this->owner->id);
    }

    private function balance(string $bucket = 'cash'): float
    {
        return round((float) (new MoneyFlow($this->shop->id))->balances()->filter(fn ($row, $key) => str_starts_with($key, $bucket))->sum('balance'), 2);
    }

    public function test_a_riders_cash_is_held_until_it_is_handed_in_parcel_by_parcel(): void
    {
        $rider = $this->rider('Kashif');
        [$one, $two] = [$this->delivered($rider), $this->delivered($rider, ['cod_amount' => '1500'])];
        $this->delivered($rider, ['cod_amount' => '']);
        $this->assertSame([4500.0, 0.0], [CodDeposits::heldBy($rider), $this->balance()]);

        $this->refused('counted', fn () => $this->hand($rider, [$one], '3000.01'));
        $this->refused('counted', fn () => $this->hand($rider, [$one], ''));
        $this->refused('parcels', fn () => $this->hand($rider, [], 5));
        $this->refused('parcels', fn () => $this->hand($this->rider('Waseem'), [$one], 3000));
        $this->refused('date', fn () => CodDeposits::take($rider, [$one->id], ['counted' => 3000, 'date' => now()->subDay()->toDateString()], self::CASH, null));
        $this->refused('paidFrom', fn () => $this->hand($rider, [$one], 3000, [null, null]));
        $this->assertSame(0, CodDeposit::count());

        $this->hand($rider, [$one], 3000);
        $this->assertSame([1500.0, 3000.0, 0], [CodDeposits::heldBy($rider), $this->balance(), EmployeeAdvance::count()]);
        // The same parcel can't be handed in twice.
        $this->refused('parcels', fn () => $this->hand($rider, [$one, $two], 4500));
    }

    public function test_a_shortage_is_the_riders_debt_and_the_shipper_is_still_owed_in_full(): void
    {
        $rider = $this->rider('Kashif');
        $parcel = $this->delivered($rider);
        $bank = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'Bank']);
        $deposit = $this->hand($rider, [$parcel], 2600, ['account', $bank->id]);

        $this->assertSame([400.0, 400.0], [(float) $deposit->shortage, $rider->employee->advanceBalance()]);
        // The account moved by what was counted.
        $this->assertSame([2600.0, 0.0], [$this->balance('account:'.$bank->id), $this->balance()]);
        $this->assertSame(2805.0, ShipperPayouts::quote($this->shipper, ShipperPayouts::waiting($this->shipper))['net']);

        // The shortage goes only with its deposit.
        $advance = EmployeeAdvance::sole();
        $this->refused('advance', fn () => Payroll::cancelAdvance($advance, null));

        // Repaid in part, then the rest forgiven: a cost, with no money leaving twice.
        Payroll::recordAdvance($rider->employee, AdvanceType::Repaid, 100, now()->toDateString(), null, null, null);
        $this->refused('deposit', fn () => CodDeposits::cancel($deposit, null));
        $this->assertFalse((bool) $this->shop->fresh()->ledger_enabled && ! $this->shop->fresh()->ledger_started_at);
        Volt::test('cod.index')->assertSee('Rs 300.00')->call('openAdvance', $rider->id, 'written_off')->assertSet('amount', '300')->set('amount', '500')->call('saveAdvance')->assertHasErrors('amount')
            ->set('amount', '300')->call('saveAdvance')->assertHasNoErrors();
        $this->assertSame([0.0, 300.0], [$rider->employee->advanceBalance(), (float) Expense::sole()->amount]);
        $this->assertSame([2600.0, 100.0], [$this->balance('account:'.$bank->id), $this->balance()]);
    }

    public function test_a_wrong_deposit_is_undone_with_its_shortage_until_the_shipper_is_paid(): void
    {
        $rider = $this->rider('Kashif');
        $parcel = $this->delivered($rider);
        $deposit = $this->hand($rider, [$parcel], 2000);
        $this->assertStringContainsString('already handed in', ParcelDeliveries::undoProblem($parcel->fresh()));

        Volt::test('cod.index', ['tab' => 'deposits'])->call('cancelDeposit', $deposit->id);
        $this->assertTrue($deposit->fresh()->isCancelled());
        $this->assertSame([3000.0, 0.0, 0.0], [CodDeposits::heldBy($rider), $rider->employee->advanceBalance(), $this->balance()]);
        $this->assertNull(ParcelDeliveries::undoProblem($parcel->fresh()));

        $deposit = $this->hand($rider, [$parcel], 3000);
        $this->pay([$parcel]);
        $this->assertStringContainsString('already paid', $this->refused('deposit', fn () => CodDeposits::cancel($deposit, null)));
    }

    public function test_a_payout_is_only_for_cash_in_hand_and_takes_off_the_charges(): void
    {
        $rider = $this->rider('Kashif');
        [$one, $two] = [$this->delivered($rider), $this->delivered($rider)];
        $this->assertCount(0, ShipperPayouts::waiting($this->shipper), 'A rider still has it.');
        $this->refused('parcels', fn () => $this->pay([$one]));

        $this->hand($rider, [$one], 3000);
        $back = $this->returned();
        $prepaid = $this->delivered($rider, ['cod_amount' => '']);
        $this->assertEqualsCanonicalizing([$one->id, $back->id, $prepaid->id], ShipperPayouts::waiting($this->shipper)->pluck('id')->all());

        Volt::test('cod.pay', ['customer' => $this->shipper])->assertSeeInOrder(['Rs 3,000.00', 'Rs 442.50', 'Rs 2,557.50'])->assertDontSee('Tax withheld')
            ->set('reference', 'IBFT 991')->call('pay')->assertHasNoErrors()->assertRedirect(route('cod.payout', $payout = ShipperPayout::sole()));

        // 195 + 82.50 for the return + 165 for the prepaid one, one bill, paid out of the COD.
        $sale = $payout->sale;
        $this->assertSame([3000.0, 442.5, 0.0, 2557.5], [(float) $payout->cod_total, (float) $payout->charges, (float) $payout->tax_withheld, (float) $payout->net_amount]);
        $this->assertSame([442.5, 0.0], [(float) $sale->total, (float) $sale->amountDue()]);
        $this->assertSame(['Delivery charges, 2 parcels', 'Return charges, 1 parcel'], $sale->items->pluck('product_name')->all());
        $this->assertSame(442.5, $this->balance(), 'The courier keeps its charges and nothing else.');
        $this->assertSame([$payout->id, $sale->id, null], [$one->fresh()->shipper_payout_id, $one->fresh()->sale_id, $back->fresh()->shipper_payout_id]);

        $this->refused('parcels', fn () => $this->pay([$one]));
        $this->assertCount(0, ShipperPayouts::waiting($this->shipper));
        $this->get(route('cod.payout', $payout))->assertOk()->assertSee('IBFT 991')->assertSee($back->tracking_number);
        $this->get(route('sales.show', $sale))->assertOk()->assertSee('Taken off COD');
        $this->assertStringStartsWith('%PDF', app(ShipperPayoutPdfService::class)->render($payout));
        $this->assertNotNull($two->fresh());
    }

    public function test_a_shipper_billed_monthly_gets_all_of_their_cod(): void
    {
        $this->terms(['billing' => 'monthly']);
        $rider = $this->rider('Kashif');
        $parcel = $this->delivered($rider);
        $this->returned();
        $this->hand($rider, [$parcel], 3000);

        $this->assertSame([$parcel->id], ShipperPayouts::waiting($this->shipper)->pluck('id')->all());
        $payout = $this->pay([$parcel]);
        $this->assertSame([3000.0, 0.0, null], [(float) $payout->net_amount, (float) $payout->charges, $payout->sale_id]);
        $this->assertSame([0, 195.0, null], [Sale::count(), (float) $parcel->fresh()->charged_amount, $parcel->fresh()->sale_id]);

        // Moved to "off their COD" later: the charges still owed come off the next payout, once.
        $this->terms(['billing' => 'cod']);
        $this->assertSame([0.0, 277.5], [($quote = ShipperPayouts::quote($this->shipper, ShipperPayouts::waiting($this->shipper)))['cod'], $quote['charges']]);
    }

    public function test_tax_is_off_until_a_rate_is_given_and_is_worked_out_on_the_gross_cod_of_each_parcel(): void
    {
        $setup = Volt::test('courier-setup.index')->assertSet('codTaxEnabled', false)->assertSet('codTaxRate', '')
            ->set('codTaxEnabled', true)->call('saveCodTax')->assertHasErrors('codTaxRate')
            ->set('codTaxRate', '51')->call('saveCodTax')->assertHasErrors('codTaxRate');
        $rider = $this->rider('Kashif');
        $parcels = [$this->delivered($rider, ['cod_amount' => '3333']), $this->delivered($rider, ['cod_amount' => '1111'])];
        $this->hand($rider, $parcels, 4444);
        $this->assertSame(0.0, ShipperPayouts::quote($this->shipper, ShipperPayouts::waiting($this->shipper))['tax']);

        $setup->set('codTaxRate', '2.5')->call('saveCodTax')->assertHasNoErrors();
        // 83.33 and 27.78 (rounded parcel by parcel), whatever the charges are.
        Volt::test('cod.pay', ['customer' => $this->shipper])->assertSee('Tax withheld, 2.5% of the COD')->assertSee('Rs 111.11')->assertSee('83.33')->assertSee('27.78');
        $payout = $this->pay($parcels);
        $charges = 165 + 33.33 + 165 + 20;
        $this->assertSame([111.11, 2.5, round(4444 - 111.11 - $charges, 2)], [(float) $payout->tax_withheld, (float) $payout->tax_rate, (float) $payout->net_amount]);
        $this->assertSame([83.33, 27.78], $payout->items->map(fn ($item) => (float) $item->tax_withheld)->all());

        // A later rate leaves it alone, and off means off.
        CourierSettings::saveCodTax($this->shop, false, 4);
        $this->assertSame(2.5, (float) $payout->fresh()->tax_rate);
        $this->get(route('cod.payout', $payout))->assertSee('Tax withheld, 2.5% of the COD');
        $html = view('pdf.shipper-payout', ['payout' => $payout, 'shop' => $this->shop, 'items' => $payout->items, 'days' => collect(), 'codCount' => 2])->render();
        $this->assertStringContainsString('Tax withheld, 2.5% of the COD', $html);
        $this->assertStringContainsString('full COD of each parcel, before our charges', $html);

        // Held until paid over; not more than is held, and the payout can't be undone from under it.
        $this->assertSame(111.11, ShipperPayouts::taxHeld($this->shop->id));
        Volt::test('cod.index', ['tab' => 'payouts'])->assertSee('Rs 111.11')->call('openTax')->assertSet('amount', '111.11')->set('amount', '200')->call('payTax')->assertHasErrors('amount')
            ->set('amount', '111.11')->set('note', 'CPR 1')->call('payTax')->assertHasNoErrors()->assertSee('CPR 1');
        $this->assertSame([0.0, 0.0], [ShipperPayouts::taxHeld($this->shop->id), OwnerMoney::withheldBalance($this->shop->id)]);
        $this->assertSame(round($charges, 2), $this->balance());
        $this->refused('payout', fn () => ShipperPayouts::cancel($payout, null));
        Volt::test('cod.index', ['tab' => 'payouts'])->call('cancelTax', WithholdingPayment::sole()->id);
        ShipperPayouts::cancel($payout, null);
        $this->assertSame(4444.0, $this->balance());
    }

    public function test_charges_more_than_the_cod_are_not_a_payout(): void
    {
        $back = $this->returned();
        $this->assertStringContainsString('Rs 82.50 more', $this->refused('parcels', fn () => $this->pay([$back])));
        $this->assertSame([0, 0], [ShipperPayout::count(), Sale::count()]);
    }

    public function test_a_cancelled_payout_leaves_everything_as_it_was(): void
    {
        $rider = $this->rider('Kashif');
        $parcel = $this->delivered($rider);
        $this->hand($rider, [$parcel], 3000);
        $payout = $this->pay([$parcel]);
        $this->assertStringContainsString('Cancel that payout first', ParcelDeliveries::undoProblem($parcel->fresh()));

        // The bill goes with the payout, never on its own.
        $this->assertStringContainsString($payout->number(), $this->refused('cancelReason', fn () => CancelSale::handle($payout->sale, null)));
        Volt::test('cod.payout', ['payout' => $payout])->call('cancel')->assertSee('Cancelled');

        $this->assertTrue($payout->sale->fresh()->isCancelled());
        $this->assertSame([null, null, 3000.0], [$parcel->fresh()->shipper_payout_id, $parcel->fresh()->sale_id, $this->balance()]);
        $this->assertCount(1, $payout->items, 'The statement stays readable.');
        $this->refused('payout', fn () => ShipperPayouts::cancel($payout, null));
        $this->assertSame(2805.0, (float) $this->pay([$parcel])->net_amount);
    }

    public function test_a_receiver_who_comes_to_the_office_pays_there(): void
    {
        $parcel = $this->book();
        $this->refused('parcel', fn () => ParcelDeliveries::collect($parcel, 'Ayesha', self::CASH, null));
        Consignments::receive($parcel, null);
        Volt::test('parcels.show', ['parcel' => $parcel->fresh()])->assertSee('Rs 3,000.00')->call('collected')->assertHasErrors('receivedBy')->set('receivedBy', 'Ayesha')->call('collected')->assertHasNoErrors()->assertSee('at your office');

        $this->assertSame([Status::Delivered, 195.0], [$parcel->fresh()->status, (float) $parcel->fresh()->charged_amount]);
        $this->assertSame([3000.0, 1], [$this->balance(), ShipperPayouts::waiting($this->shipper)->count()]);
        $this->refused('deposit', fn () => CodDeposits::cancel(CodDeposit::sole(), null));

        ParcelDeliveries::undo($parcel->fresh(), 'Wrong one', null);
        $this->assertSame([Status::AtOffice, 0.0, null], [$parcel->fresh()->status, $this->balance(), $parcel->fresh()->cod_deposit_id]);
    }

    public function test_the_courier_charges_its_own_sales_tax_on_its_charges_only(): void
    {
        $this->shop->forceFill(['sales_tax_enabled' => true, 'sales_tax_rate' => 16, 'sales_tax_card_rate' => 16])->save();
        $rider = $this->rider('Kashif');
        $parcel = $this->delivered($rider);
        $this->hand($rider, [$parcel], 3000);
        $payout = $this->pay([$parcel]);
        $this->assertSame([195.0, 31.2, 2773.8, 226.2, 0.0], [(float) $payout->charges, (float) $payout->sales_tax, (float) $payout->net_amount, (float) $payout->sale->total, (float) $payout->sale->amountDue()]);
    }

    public function test_the_ledger_agrees_with_every_rupee(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $this->shop = $this->shop->fresh()->ledger_started_at ? $this->shop->fresh() : StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
        $this->actingAs($this->owner->fresh());
        CourierSettings::saveCodTax($this->shop, true, 2);
        $rider = $this->rider('Kashif');
        $parcels = [$this->delivered($rider), $this->delivered($rider), $this->delivered($rider)];
        CodDeposits::cancel($this->hand($rider, [$parcels[0]], 100), null);
        $this->hand($rider, array_slice($parcels, 0, 2), 5900);
        ShipperPayouts::cancel($this->pay([$parcels[1]]), null);
        $this->pay([$parcels[0]]);
        Payroll::writeOffAdvance($rider->employee, 40, now()->toDateString(), null, null);
        OwnerMoney::payOverWithheld($this->shop, 25, now()->toDateString(), 'cash', null, null, null, WithholdingPayment::KIND_COD);

        app(LedgerPoster::class)->drain(limit: 100000);
        $this->assertNull(LedgerOutbox::whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'));

        $balance = fn (string $code) => (int) LedgerLine::whereIn('ledger_account_id', LedgerAccount::where('shop_id', $this->shop->id)->where('code', $code)->pluck('id'))->sum('amount_paise');
        $this->assertSame(300000, $balance(Chart::COD_TO_HAND_IN), 'One parcel is still with the rider.');
        $this->assertSame(-600000, $balance(Chart::COD_OWED));
        $this->assertSame([-3500, 6000, -19500], [$balance(Chart::WITHHOLDINGS), $balance(Chart::EMPLOYEE_ADVANCES), $balance(Chart::SERVICE_SALES)]);
        // 5,900 counted, 2,745 to the shipper, 25 of the tax: the same as Cash & Balances.
        $this->assertSame([313000, 3130.0], [$balance(Chart::CASH), $this->balance()]);
        $this->assertSame(SalePaymentMethod::Cod, Sale::latest('id')->first()->payments()->latest('id')->first()->payment_method);

        foreach ((new LedgerHealthReport($this->shop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'] ?? 0.0, abs($check['unexplained']), "{$check['label']}: ledger {$check['ledger']}, records {$check['records']}, explained {$check['explained']}");
        }
    }

    public function test_only_whoever_has_the_screen_and_only_their_own_courier(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->delivered($rider);
        $this->actingAs($login)->get(route('rider.home'))->assertSee('Rs 3,000');
        $this->actingAs($this->owner);
        $deposit = $this->hand($rider, [$parcel], 2500);
        $this->get(route('cod.index'))->assertSee("'written_off')", false);
        $payout = $this->pay([$parcel]);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Counter', 'permissions' => ['parcels', 'cod-cash']]);
        $cashier = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => false, 'role_id' => $role->id]);
        $this->actingAs($cashier)->get(route('cod.index'))->assertOk()->assertDontSee("'written_off')", false);
        Volt::test('cod.index')->call('openAdvance', $rider->id, 'written_off')->call('saveAdvance')->assertForbidden();
        $role->update(['permissions' => ['parcels']]);
        $this->actingAs($cashier->fresh())->get(route('cod.index'))->assertForbidden();
        $this->actingAs($login->fresh())->get(route('cod.index'))->assertRedirect(route('rider.home'));

        $theirs = Shop::create(['name' => 'Other', 'business_category' => 'local_courier']);
        $this->actingAs(User::factory()->create(['shop_id' => $theirs->id, 'is_owner' => true]));
        $this->get(route('cod.payout', $payout))->assertNotFound();
        $this->get(route('cod.pay', $this->shipper))->assertNotFound();

        foreach (['riders', 'shippers', 'deposits', 'payouts'] as $tab) {
            $this->get(route('cod.index', ['tab' => $tab]))->assertOk()->assertDontSee('Ali Traders')->assertDontSee('Kashif')->assertDontSee($deposit->number());
        }
    }
}
