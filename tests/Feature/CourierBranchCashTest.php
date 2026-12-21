<?php

namespace Tests\Feature;

use App\Actions\CodDeposits;
use App\Actions\CodRemittances;
use App\Actions\ShipperPayouts;
use App\Actions\StartLedger;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Branch;
use App\Models\CodDeposit;
use App\Models\CodRemittance;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\LedgerOutbox;
use App\Models\ShopAccount;
use App\ReportQueries\LedgerHealthReport;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** A branch's COD on its way to head office, where every shipper is paid from. */
class CourierBranchCashTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private const CASH = ['cash', null];

    private CourierRider $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpNetwork();
        $this->rider = $this->rider('Multani', ['branch_id' => $this->multan->id]);
    }

    private function refused(string $key, \Closure $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors(), json_encode($e->errors()));

            return;
        }

        $this->fail("Expected {$key} to be refused.");
    }

    /** @return array{0: Consignment, 1: CodDeposit} Rs 3,000 delivered in Multan and handed in there */
    private function codAtMultan(array $into = self::CASH): array
    {
        $parcel = $this->deliveredBy($this->rider, $this->toMultan());

        return [$parcel, CodDeposits::take($this->rider, [$parcel->id], ['counted' => 3000], $into, null)];
    }

    private function send(CodDeposit $deposit, array $data = []): CodRemittance
    {
        return CodRemittances::send($this->shop->id, $this->multan->id, [$deposit->id], $data, null);
    }

    private function cash(Branch $branch): float
    {
        return (float) (new MoneyFlow($this->shop->id))->balances()['cash:'.$branch->id]['balance'];
    }

    public function test_a_shipper_is_paid_only_once_the_cash_is_at_head_office(): void
    {
        [$parcel, $deposit] = $this->codAtMultan();
        $this->assertFalse($deposit->fresh()->at_head_office);
        $this->assertSame([3000.0, 0.0], [$this->cash($this->multan), $this->cash($this->lahore)]);
        $this->assertCount(0, ShipperPayouts::waiting($this->shipper));

        $remittance = $this->send($deposit, ['other' => '500']);
        $this->assertSame([-500.0, 0.0], [$this->cash($this->multan), $this->cash($this->lahore)], 'On its way it is in nobody\'s drawer.');
        $this->assertCount(0, ShipperPayouts::waiting($this->shipper));
        $this->refused('deposits', fn () => $this->send($deposit));
        $this->refused('deposit', fn () => CodDeposits::cancel($deposit, null));

        CodRemittances::receive($remittance, ['counted' => 3500], self::CASH, null);
        $this->assertSame([-500.0, 3500.0], [$this->cash($this->multan), $this->cash($this->lahore)]);
        $payout = ShipperPayouts::pay($this->shipper, [$parcel->id], [], self::CASH, null);
        $this->assertSame($this->lahore->id, $payout->branch_id);
        $this->refused('remittance', fn () => CodRemittances::cancel($remittance, null));

        ShipperPayouts::cancel($payout, null);
        CodRemittances::cancel($remittance, null);
        $this->assertSame([3000.0, 0.0], [$this->cash($this->multan), $this->cash($this->lahore)]);
        CodDeposits::cancel($deposit->fresh(), null);
        $this->assertSame(0.0, $this->cash($this->multan));
    }

    public function test_counted_short_the_difference_is_the_branchs_to_explain_and_the_shipper_is_owed_in_full(): void
    {
        [$parcel, $deposit] = $this->codAtMultan();
        $remittance = $this->send($deposit);
        $this->refused('counted', fn () => CodRemittances::receive($remittance, ['counted' => 3001], self::CASH, null));
        $this->refused('counted', fn () => CodRemittances::receive($remittance, ['counted' => ''], self::CASH, null));
        $this->refused('paidFrom', fn () => CodRemittances::receive($remittance, ['counted' => 3000], [null, null], null));
        $this->refused('date', fn () => CodRemittances::receive($remittance, ['counted' => 3000, 'date' => now()->subDay()->toDateString()], self::CASH, null));

        CodRemittances::receive($remittance, ['counted' => 2800], self::CASH, null);
        $this->assertSame([200.0, 2800.0], [$this->cash($this->multan), $this->cash($this->lahore)]);
        $this->assertSame(200.0, $remittance->fresh()->shortBy());
        $this->assertSame(3000.0, ShipperPayouts::quote($this->shipper, ShipperPayouts::waiting($this->shipper))['cod']);
    }

    public function test_cod_put_straight_into_head_offices_account_or_taken_there_needs_no_sending(): void
    {
        $bank = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'Bank']);
        $drawer = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Multan drawer', 'provider_type' => 'Cash', 'branch_id' => $this->multan->id]);
        [, $deposit] = $this->codAtMultan(['account', $bank->id]);
        $this->assertTrue($deposit->fresh()->at_head_office);
        $this->refused('paidFrom', fn () => $this->codAtMultan(['account', $drawer->id]));

        $lahori = $this->rider('Lahori');
        $parcel = $this->deliveredBy($lahori, $this->book());
        $this->assertTrue(CodDeposits::take($lahori, [$parcel->id], ['counted' => 3000], self::CASH, null)->fresh()->at_head_office);
        $this->assertCount(2, ShipperPayouts::waiting($this->shipper));
        $this->refused('branch', fn () => CodRemittances::send($this->shop->id, $this->lahore->id, [], ['other' => 100], null));
    }

    public function test_someone_at_a_branch_cannot_receive_for_head_office_or_pay_a_shipper(): void
    {
        [$parcel, $deposit] = $this->codAtMultan();
        $remittance = $this->send($deposit);
        $this->actingAs($this->branchStaff($this->multan));
        $this->refused('counted', fn () => CodRemittances::receive($remittance, ['counted' => 3000], self::CASH, null));
        $this->refused('parcels', fn () => ShipperPayouts::pay($this->shipper, [$parcel->id], [], self::CASH, null));

        // Working at Main isn't enough: head office is whoever was given every branch.
        $this->actingAs($this->branchStaff($this->lahore));
        $this->refused('counted', fn () => CodRemittances::receive($remittance, ['counted' => 3000], self::CASH, null));
        $office = $this->branchStaff($this->lahore);
        $office->update(['branch_id' => null]);
        $this->actingAs($office->fresh());
        CodRemittances::receive($remittance, ['counted' => 3000], self::CASH, null);
        $this->assertTrue($deposit->fresh()->at_head_office);
        // Another branch doesn't see it.
        $this->actingAs($this->branchStaff($this->karachi));
        $this->assertSame([0, 0], [CodRemittance::count(), CodDeposit::count()]);
    }

    public function test_the_ledger_follows_the_cash_through_the_road(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $this->shop = $this->shop->fresh()->ledger_started_at ? $this->shop->fresh() : StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
        $balance = function (string $code): int {
            app(LedgerPoster::class)->drain(limit: 100000);
            $this->assertNull(LedgerOutbox::whereNotNull('last_error')->value('last_error'));

            return (int) LedgerLine::whereIn('ledger_account_id', LedgerAccount::where('shop_id', $this->shop->id)->where('code', $code)->pluck('id'))->sum('amount_paise');
        };
        [, $deposit] = $this->codAtMultan();
        $remittance = $this->send($deposit);
        $this->assertSame([0, 300000], [$balance(Chart::CASH), $balance(Chart::CASH_IN_TRANSIT)]);
        CodRemittances::receive($remittance, ['counted' => 2900], self::CASH, null);
        $this->assertSame([300000, 0], [$balance(Chart::CASH), $balance(Chart::CASH_IN_TRANSIT)], 'Rs 100 of it is on Multan\'s cash again.');
        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'));

        foreach ((new LedgerHealthReport($this->shop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'] ?? 0.0, abs($check['unexplained']), $check['label']);
        }
        CodRemittances::cancel($remittance, null);
        $this->assertSame([300000, 0], [$balance(Chart::CASH), $balance(Chart::CASH_IN_TRANSIT)]);
    }
}
