<?php

namespace Tests\Feature;

use App\Actions\Payroll;
use App\Actions\PayrollTaxSettings;
use App\Enums\StatutoryDeduction;
use App\Models\DeductionType;
use App\Models\Employee;
use App\Models\Payslip;
use App\Models\PayslipLine;
use App\Models\Shop;
use App\Models\User;
use App\Support\PayrollTax;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * Income tax withheld on salaries by the FBR slabs, EOBI and social security,
 * suggested on each draft payslip and always open to change.
 */
class PayrollTaxTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Employee $ali;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-15 08:00:00');
        $this->shop = Shop::create(['name' => 'Payroll shop', 'business_category' => 'trading_company', 'payroll_enabled' => true]);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        $this->ali = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Ali', 'salary_type' => 'fixed', 'rate' => 100000]);
    }

    protected function draft(string $month, ?Employee $employee = null): Payslip
    {
        Payroll::generate($this->shop->id, $month, null, $this->owner->id);

        return Payslip::where('employee_id', ($employee ?? $this->ali)->id)->whereDate('period', $month.'-01')->sole()->load('lines');
    }

    protected function line(Payslip $payslip, StatutoryDeduction $statutory): ?PayslipLine
    {
        return $payslip->lines->firstWhere('deduction_type_id', PayrollTax::type($this->shop->id, $statutory)->id);
    }

    protected function on(array $settings = []): void
    {
        PayrollTaxSettings::save($this->shop, $settings + ['payroll_tax_enabled' => true, 'eobi_enabled' => false, 'eobi_employee_percent' => 1,
            'eobi_employer_percent' => 5, 'social_security_enabled' => false, 'social_security_percent' => 6]);
        $this->shop->refresh();
        // actingAs keeps this user object between calls: drop its copy of the shop from before.
        $this->owner->unsetRelation('shop');
    }

    public function test_the_slabs_give_the_years_tax(): void
    {
        $this->assertSame(0.0, PayrollTax::annualTax(2027, 600000));
        $this->assertSame(6000.0, PayrollTax::annualTax(2027, 1200000));
        $this->assertSame(136000.0, PayrollTax::annualTax(2027, 2300000));
        $this->assertSame(1424000.0 + 0.35 * 1000000, PayrollTax::annualTax(2027, 8000000));
        $this->assertSame(round((616000 + 0.35 * 7900000) * 1.09, 2), PayrollTax::annualTax(2026, 12000000), 'Tax year 2026 adds the 9% surcharge');
        $this->assertNull(PayrollTax::annualTax(2040, 1000000));
        $this->assertSame([2027, 2026], [PayrollTax::taxYear(Carbon::parse('2026-07-01')), PayrollTax::taxYear(Carbon::parse('2026-06-30'))]);
    }

    public function test_nothing_is_worked_out_until_the_shop_turns_it_on(): void
    {
        $slip = $this->draft('2026-07');

        $this->assertCount(0, $slip->lines);
        $this->assertNull($slip->employer_eobi);
        $this->assertSame(0, DeductionType::whereNotNull('statutory')->count());
    }

    public function test_the_tax_is_spread_over_the_year_and_a_raise_is_spread_over_the_months_left(): void
    {
        $this->on();

        // 100,000 a month from July: 1.2M a year, tax 6,000, 500 a month.
        $july = $this->draft('2026-07');
        $tax = $this->line($july, StatutoryDeduction::IncomeTax);
        $this->assertSame(['500.00', 'Income tax withheld', false], [(string) $tax->amount, $tax->label, $tax->reduces_cost]);
        $this->assertSame([100000.0, 99500.0], [(float) $july->salary_cost, (float) $july->net_pay], 'Withheld tax is still salary cost, not take-home');
        $this->assertStringContainsString('12 months left', $july->tax_working[0]);
        Payroll::pay($july, '2026-07-31', null, $this->owner->id);

        // A raise to 200,000 in August: 100,000 + 11 x 200,000 = 2.3M, tax 136,000 less 500 withheld, over 11 months.
        $this->ali->update(['rate' => 200000]);
        $august = $this->draft('2026-08');
        $this->assertSame((string) round((136000 - 500) / 11).'.00', (string) $this->line($august, StatutoryDeduction::IncomeTax)->amount);
        $this->assertStringContainsString('Rs 500 already withheld', $august->tax_working[0]);
    }

    public function test_a_joiner_mid_year_is_taxed_on_the_months_left_and_told_to_check(): void
    {
        $this->on();

        // November: 8 months left, 800,000, tax 2,000, 250 a month.
        $slip = $this->draft('2026-11');
        $this->assertSame('250.00', (string) $this->line($slip, StatutoryDeduction::IncomeTax)->amount);
        $this->assertStringContainsString('No earlier payslip', $slip->tax_working[0]);
    }

    public function test_eobi_and_social_security_follow_the_shops_rates_and_who_is_covered(): void
    {
        $this->on(['payroll_tax_enabled' => false, 'eobi_enabled' => true, 'eobi_wage_base' => 40000, 'social_security_enabled' => true,
            'social_security_ceiling' => 50000]);
        $this->ali->update(['eobi_covered' => true, 'social_security_covered' => true]);
        $sara = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Sara', 'salary_type' => 'fixed', 'rate' => 30000, 'eobi_covered' => true,
            'social_security_covered' => true]);
        $bilal = Employee::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'salary_type' => 'fixed', 'rate' => 30000]);

        $ali = $this->draft('2026-11');
        $this->assertSame('400.00', (string) $this->line($ali, StatutoryDeduction::Eobi)->amount);
        $this->assertSame(['2000.00', null], [(string) $ali->employer_eobi, $ali->employer_social_security], 'Above the ceiling: no social security');
        $this->assertNull($this->line($ali, StatutoryDeduction::IncomeTax), 'Income tax is off');

        $sara = Payslip::where('employee_id', $sara->id)->sole();
        $this->assertSame(['2000.00', '1800.00'], [(string) $sara->employer_eobi, (string) $sara->employer_social_security]);
        $this->assertSame(30000.0 - 400, (float) $sara->net_pay, 'Only the employee share comes from pay');

        $bilal = Payslip::where('employee_id', $bilal->id)->with('lines')->sole();
        $this->assertCount(0, $bilal->lines);
        $this->assertNull($bilal->employer_eobi);

        $html = view('pdf.payslip', ['payslip' => $sara->load('lines', 'shop')])->render();
        $this->assertStringContainsString('Paid by the employer', $html);
        $this->assertStringContainsString('1,800.00', $html);
    }

    public function test_the_owner_can_change_the_tax_and_work_it_out_again(): void
    {
        $this->on();
        $slip = $this->draft('2026-07');
        $type = PayrollTax::type($this->shop->id, StatutoryDeduction::IncomeTax);

        $saved = Payroll::saveDraft($slip, ['rate' => 100000, 'days' => null, 'advance_recovery' => 0,
            'lines' => [['kind' => PayslipLine::DEDUCTION, 'amount' => 750, 'deduction_type_id' => $type->id]]]);
        $this->assertSame([750.0, 99250.0], [(float) $saved->lines->sole()->amount, (float) $saved->net_pay]);

        $page = Volt::test('payroll.run')->set('period', '2026-07')->call('openEdit', $slip->id)->assertSet('editLines.1.amount', '750.00')->set('editRate', '150000')->call('workOutTax');
        // 150,000 x 12 = 1.8M: 6,000 + 11% of 600,000 = 72,000, 6,000 a month.
        $this->assertSame(['6000'], collect($page->get('editLines'))->pluck('amount')->map(fn ($a) => (string) (float) $a)->values()->all(),
            'The old tax line is replaced, not added to');
        $page->assertSee('How the tax was worked out')->call('saveEdit')->assertHasNoErrors();
        $this->assertSame('6000.00', (string) $slip->fresh('lines')->lines->sole()->amount);
    }

    public function test_an_employee_can_be_left_out_and_the_settings_are_checked(): void
    {
        $this->on();
        $this->ali->update(['withhold_income_tax' => false]);
        $this->assertCount(0, $this->draft('2026-07')->lines);

        try {
            PayrollTaxSettings::save($this->shop, ['eobi_enabled' => true, 'eobi_wage_base' => '', 'eobi_employee_percent' => 1, 'eobi_employer_percent' => 5,
                'social_security_percent' => 6]);
            $this->fail('EOBI needs the wage it is charged on.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('eobi_wage_base', $e->errors());
        }

        Volt::test('payroll.deduction-types')->set('tax.eobi_enabled', true)->set('tax.eobi_wage_base', '40000')->call('saveTax')->assertHasNoErrors();
        $this->assertSame(['40000.00', true], [(string) $this->shop->fresh()->eobi_wage_base, $this->shop->fresh()->eobi_enabled]);

        Volt::test('payroll.employees')->call('openEdit', $this->ali->id)->assertSee('Registered with EOBI')->set('eobiCovered', true)->call('save');
        $this->assertTrue($this->ali->fresh()->eobi_covered);
    }
}
