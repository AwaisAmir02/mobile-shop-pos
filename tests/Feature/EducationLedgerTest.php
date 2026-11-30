<?php

namespace Tests\Feature;

use App\Actions\CustomerPayments;
use App\Actions\FeeVouchers;
use App\Actions\StartLedger;
use App\Enums\FeeChargeKind;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\FeeVoucher;
use App\Models\LedgerAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/** Fee vouchers in the double-entry ledger: fee income, concessions, payments, reissues. */
class EducationLedgerTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();

        // Already started under LEDGER_FORCE_ON.
        if (! $this->shop->fresh()->ledger_enabled) {
            $this->shop->forceFill(['ledger_enabled' => true])->saveQuietly();
            StartLedger::handle($this->shop);
        }
    }

    protected function balance(string $code): float
    {
        $id = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', $code)->value('id');

        return $id === null ? 0.0 : round(DB::table('ledger_lines')->where('ledger_account_id', $id)->sum('amount_paise') / 100, 2);
    }

    protected function drain(): void
    {
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));
    }

    public function test_every_fee_money_path_posts_and_balances(): void
    {
        $this->ali->update(['concession_percent' => 10]);
        FeeVouchers::addCharge($this->butt, FeeChargeKind::Concession, 500, 'Sibling', null, null, $this->owner->id);
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);
        $khan = FeeVoucher::where('customer_id', $this->khan->id)->firstOrFail();
        FeeVouchers::addCharge($this->khan, FeeChargeKind::Fine, 200, 'Late fine', null, null, $this->owner->id, $khan);
        CustomerPayments::receiveAtCounter($this->khan, 4000, 'cash', null, $this->owner->id);
        CustomerPayments::receiveAtCounter($this->butt, 2500, 'cash', null, $this->owner->id);

        $this->drain();

        // Khan: 3,000 + 3,500 + 200 fine, less 300 concession; Butt: 3,000 less 500. Gross fees count the reissued voucher once.
        $this->assertSame(-9700.0, $this->balance(Chart::FEE_INCOME));
        $this->assertSame(800.0, $this->balance(Chart::DISCOUNTS));
        $this->assertSame(0.0, $this->balance(Chart::SALES));
        $this->assertSame(6400.0 - 4000.0, $this->balance(Chart::RECEIVABLE));
        $this->assertSame(6500.0, $this->balance(Chart::CASH));
    }

    public function test_a_shop_without_fees_gets_no_fee_income_account(): void
    {
        $this->drain();

        $this->assertNotContains(Chart::FEE_INCOME, LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->pluck('code')->all());
    }
}
