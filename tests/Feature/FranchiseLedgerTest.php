<?php

namespace Tests\Feature;

use App\Actions\Franchises;
use App\Actions\ParcelDeliveries;
use App\Actions\ParcelHubs;
use App\Actions\StartLedger;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\Consignment;
use App\Models\Franchise;
use App\Models\LedgerAccount;
use App\Models\LedgerLine;
use App\Models\LedgerOutbox;
use App\ReportQueries\LedgerHealthReport;
use App\ReportQueries\LedgerStatements;
use App\Support\BatchExpiry;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** A franchise's share is a cost and a debt in the ledger the day it is earned; paying it only clears the debt (owner, 2026-12-21). */
class FranchiseLedgerTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    /** 25% of 275 (delivery 250 + fuel 25; the COD fee of 30 is left out) plus Rs 10. */
    private const SHARE = 78.75;

    private Franchise $franchise;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNetwork();
        $this->franchise = Franchises::save($this->multan, ['owner_name' => 'Bilal', 'booking_percent' => 20, 'delivery_percent' => 25, 'delivery_fee' => 10]);
    }

    private function startLedger(): void
    {
        // Already started under LEDGER_FORCE_ON.
        $this->shop = $this->shop->fresh()->ledger_started_at ? $this->shop->fresh() : StartLedger::handle(tap($this->shop)->update(['ledger_enabled' => true]));
    }

    private function delivered(): Consignment
    {
        $parcel = $this->toMultan();
        ParcelHubs::arrive($parcel->fresh(), $this->multan->id, null);

        return $this->deliveredBy($this->rider('Rider '.uniqid(), ['branch_id' => $this->multan->id]), $parcel->fresh());
    }

    private function balance(string $code): float
    {
        return LedgerLine::whereIn('ledger_account_id', LedgerAccount::where('shop_id', $this->shop->id)->where('code', $code)->pluck('id'))->sum('amount_paise') / 100;
    }

    /** What the ledger says it cost, and still owes; the second is always the franchise's own balance. */
    private function assertPosted(float $cost, float $owed): void
    {
        app(LedgerPoster::class)->drain(limit: 100000);
        $this->assertNull(LedgerOutbox::whereNotNull('last_error')->value('last_error'));
        $this->assertEquals([$cost, $owed], [$this->balance(Chart::FRANCHISE_SHARES), -$this->balance(Chart::FRANCHISE_OWED)]);
        $this->assertEquals($owed, $this->franchise->balance());
        $this->assertSame(0, (int) LedgerLine::sum('amount_paise'));

        foreach ((new LedgerHealthReport($this->shop->fresh()))->checks() as $check) {
            $this->assertLessThanOrEqual($check['tolerance'] ?? 0.0, abs($check['unexplained']), json_encode($check));
        }
    }

    private function profitOn(string $date): float
    {
        return (float) (new LedgerStatements($this->shop->fresh()))->profitAndLoss($date, $date)['net_profit'];
    }

    public function test_the_share_costs_the_day_it_is_earned_and_paying_it_later_costs_nothing_more(): void
    {
        $this->startLedger();
        $this->assertNull(LedgerAccount::where('shop_id', $this->shop->id)->where('code', Chart::FRANCHISE_OWED)->first(), 'Only once it is used.');
        $earned = BatchExpiry::today();
        $this->delivered();
        $this->assertPosted(self::SHARE, self::SHARE);
        $this->assertEquals(-self::SHARE, $this->profitOn($earned));

        $this->travel(3)->days();
        $paid = BatchExpiry::today();
        $payment = Franchises::pay($this->franchise, ['amount' => 50], ['cash', null], null);
        $this->assertPosted(self::SHARE, 28.75);
        $this->assertEquals([-self::SHARE, 0.0], [$this->profitOn($earned), $this->profitOn($paid)]);
        $this->assertEquals([-50.0, 0.0], [$this->balance(Chart::CASH), $this->balance(Chart::EXPENSES)]);

        // The drawer still loses it once, on the day it is paid.
        $spent = fn (string $day) => abs((float) collect((new MoneyFlow($this->shop->id))->movements($day, $day))->where('source', 'expense')->sum('amount'));
        $this->assertEquals([0.0, 50.0], [$spent($earned), $spent($paid)]);

        Franchises::cancelEntry($payment, null);
        $this->assertPosted(self::SHARE, self::SHARE);
        $this->assertEquals(0.0, $this->balance(Chart::CASH));
    }

    public function test_a_reopened_parcel_takes_the_cost_back_and_a_correction_moves_both(): void
    {
        $this->startLedger();
        $parcel = $this->delivered();
        $this->assertPosted(self::SHARE, self::SHARE);
        ParcelDeliveries::undo($parcel, 'Wrong parcel', null);
        $this->assertPosted(0.0, 0.0);

        $this->deliveredBy($this->rider('Again', ['branch_id' => $this->multan->id]), $parcel->fresh());
        $correction = Franchises::adjust($this->franchise, ['amount' => -20, 'note' => 'Tape rolls'], null);
        $this->assertPosted(58.75, 58.75);
        Franchises::cancelEntry($correction, null);
        $this->assertPosted(self::SHARE, self::SHARE);

        // Paid, then reopened: they owe it back, and it is no longer a cost.
        Franchises::pay($this->franchise, ['amount' => self::SHARE], ['cash', null], null);
        ParcelDeliveries::undo($parcel->fresh(), 'Again', null);
        $this->assertPosted(0.0, -self::SHARE);
    }

    public function test_what_was_owed_before_the_ledger_started_is_in_its_opening(): void
    {
        $this->delivered();
        $this->delivered();
        Franchises::pay($this->franchise, ['amount' => self::SHARE], ['cash', null], null);
        // Under LEDGER_FORCE_ON it was posted as it happened instead.
        $cost = $this->shop->fresh()->ledger_started_at !== null ? self::SHARE * 2 : 0.0;
        $this->startLedger();
        $this->assertPosted($cost, self::SHARE);
        Franchises::pay($this->franchise, ['amount' => self::SHARE], ['cash', null], null);
        $this->assertPosted($cost, 0.0);
    }
}
