<?php

namespace Tests\Feature;

use App\Actions\FeeChallans;
use App\Actions\FeeVouchers;
use App\Models\FeeVoucher;
use App\ReportQueries\FeeVoucherRegister;
use App\Services\FeeVoucherPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/** A school's bank account and 1Bill prefix: a fixed challan number on every voucher, printed and searchable. */
class FeeBankChallanTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    protected function issue(): FeeVoucher
    {
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);

        return FeeVoucher::where('customer_id', $this->khan->id)->latest('id')->firstOrFail();
    }

    public function test_no_bank_details_means_no_challan(): void
    {
        $voucher = $this->issue();

        $this->assertNull($voucher->challan_no);
        $html = view('pdf.fee-voucher', app(FeeVoucherPdfService::class)->viewData(collect([$voucher])))->render();
        $this->assertStringNotContainsString('Challan no.', $html);
    }

    public function test_a_voucher_gets_its_number_on_issue_and_prints_it_with_the_account(): void
    {
        Volt::test('fee-setup.bank-challan')->set('bankName', 'Meezan Bank')->set('accountTitle', 'City School')
            ->set('accountNo', 'PK36MEZN0001')->set('prefix', '1234')->call('save')->assertHasNoErrors();

        $voucher = $this->issue();
        $expected = '1234'.str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT);
        $this->assertSame($expected, $voucher->challan_no);

        $html = view('pdf.fee-voucher', app(FeeVoucherPdfService::class)->viewData(collect([$voucher])))->render();
        $this->assertSame(2, substr_count($html, $expected));
        $this->assertStringContainsString('PK36MEZN0001', $html);
        $this->assertStringContainsString('1Bill', $html);

        $found = (new FeeVoucherRegister($this->shop->id, '2026-11'))->vouchers('', null, $expected);
        $this->assertSame([$voucher->id], $found->pluck('id')->all());
        $this->get(route('fee-vouchers.show', $voucher))->assertOk()->assertSee($expected);
    }

    public function test_an_older_voucher_gets_a_number_when_shown_and_keeps_it_after_the_prefix_changes(): void
    {
        $voucher = $this->issue();
        FeeChallans::saveSettings($this->shop, ['fee_bank_account_no' => '0101-55', 'fee_challan_prefix' => '']);

        $first = FeeChallans::numberFor($voucher->fresh());
        $this->assertSame(str_pad((string) $voucher->id, 8, '0', STR_PAD_LEFT), $first);

        FeeChallans::saveSettings($this->shop->fresh(), ['fee_bank_account_no' => '0101-55', 'fee_challan_prefix' => '99']);
        $this->assertSame($first, FeeChallans::numberFor($voucher->fresh()));
    }

    public function test_the_prefix_is_digits_only(): void
    {
        $this->expectException(ValidationException::class);
        FeeChallans::saveSettings($this->shop, ['fee_challan_prefix' => '12AB']);
    }
}
