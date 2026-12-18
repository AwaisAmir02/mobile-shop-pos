<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\Retainers;
use App\Actions\SalesTaxSettings;
use App\Enums\BusinessGroup;
use App\Enums\RetainerStatus;
use App\Models\Plan;
use App\Models\Retainer;
use App\Models\RetainerBill;
use App\Models\Sale;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\CompanyFixtures;
use Tests\TestCase;

/**
 * Monthly retainers (Company group P1): each bills itself on its day as an
 * unpaid invoice with the shop's sales tax, once a month, from the month it
 * was added, not while paused or after it ends; a cancelled month can be
 * billed again.
 */
class RetainersTest extends TestCase
{
    use CompanyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openCompany('agency');
    }

    protected function retainer(string $startsOn = '2026-12-01', ?string $endsOn = null, int $day = 5): Retainer
    {
        return Retainers::save(null, $this->shop->id, $this->client->id, 'Social media management', 60000, $day, $startsOn, $endsOn, $this->owner->id);
    }

    public function test_a_plan_without_the_retainers_row_bills_none_until_it_returns(): void
    {
        $this->retainer();
        $plan = Plan::create([
            'business_group' => BusinessGroup::Company, 'name' => 'No retainers', 'price' => 3000, 'billing_interval' => 'monthly',
            'features' => [], 'limits' => [], 'feature_flags' => ['tool:retainers' => false], 'trial_days' => 0, 'is_active' => true,
        ]);
        $this->shop->update(['plan_id' => $plan->id]);

        $this->assertSame(0, Retainers::billDue());
        $this->assertSame(0, RetainerBill::withoutGlobalScopes()->count());

        $plan->update(['feature_flags' => ['tool:retainers' => true]]);
        $this->assertSame(1, Retainers::billDue(), 'The waiting month bills once the row is back.');
    }

    public function test_a_retainer_is_checked(): void
    {
        foreach ([['amount' => 0], ['billDay' => 29], ['endsOn' => '2026-11-01']] as $bad) {
            try {
                Retainers::save(null, $this->shop->id, $this->client->id, 'X', $bad['amount'] ?? 1000, $bad['billDay'] ?? 1, '2026-12-01', $bad['endsOn'] ?? null, $this->owner->id);
                $this->fail('Should refuse '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey(array_key_first($bad), $e->errors());
            }
        }
    }

    public function test_the_daily_run_bills_each_month_once_with_tax_and_never_before_it_was_added(): void
    {
        SalesTaxSettings::save($this->shop, ['enabled' => true, 'rate' => 16], null, null);
        // Added on 10 Dec, starting back in October: October and November are not billed.
        $retainer = $this->retainer('2026-10-01');

        $this->assertSame(['2026-12'], Retainers::duePeriods($retainer));
        $this->assertSame(1, Retainers::billDue());
        $this->assertSame(0, Retainers::billDue(), 'Once a month.');

        $sale = Sale::sole();
        $this->assertSame(['2026-12-05', 69600.0, 69600.0, $this->client->id], [$sale->created_at->toDateString(), (float) $sale->total, $sale->amountDue(), $sale->customer_id]);
        $this->assertSame('Social media management - Dec 2026', $sale->items->first()->product_name);

        // January, through the scheduled command.
        Carbon::setTestNow('2027-01-05 01:00:00');
        Artisan::call('retainers:bill');
        $this->assertSame(['2026-12', '2027-01'], RetainerBill::orderBy('period')->pluck('period')->all());
    }

    public function test_paused_and_ended_retainers_bill_nothing(): void
    {
        $retainer = $this->retainer();
        Retainers::setStatus($retainer, RetainerStatus::Paused);
        $this->assertSame(0, Retainers::billDue());

        Retainers::setStatus($retainer->fresh(), RetainerStatus::Active);
        Retainers::setStatus($retainer->fresh(), RetainerStatus::Ended);
        $this->assertSame(0, Retainers::billDue());

        $this->expectException(ValidationException::class);
        Retainers::setStatus($retainer->fresh(), RetainerStatus::Active);
    }

    public function test_it_stops_after_its_end_date(): void
    {
        $this->retainer('2026-12-01', '2026-12-31');
        Carbon::setTestNow('2027-02-10 08:00:00');

        $this->assertSame(1, Retainers::billDue(), 'December only.');
    }

    public function test_a_cancelled_month_is_billed_again_by_hand_not_by_the_run(): void
    {
        $retainer = $this->retainer();
        $sale = Retainers::billNow($retainer, $this->owner->id);
        CancelSale::handle($sale, $this->owner->id, 'Wrong amount');

        $this->assertSame(0, Retainers::billDue(), 'The run never bills a month twice.');

        $bill = RetainerBill::sole();
        $again = Retainers::billAgain($bill, $this->owner->id);
        $this->assertSame($again->id, $bill->fresh()->sale_id);

        $this->expectException(ValidationException::class);
        Retainers::billAgain($bill->fresh(), $this->owner->id);
    }

    public function test_the_retainers_screen(): void
    {
        Volt::test('retainers.index')
            ->call('openForm')
            ->set('customerId', (string) $this->client->id)
            ->set('name', 'SEO')
            ->set('amount', '40000')
            ->set('billDay', '1')
            ->call('save')
            ->assertHasNoErrors();

        $retainer = Retainer::sole();
        Volt::test('retainers.index')->call('billNow', $retainer->id)->assertHasNoErrors();
        $this->get(route('retainers.index'))->assertOk()->assertSee('SEO')->assertSee('Dec 2026');
    }
}
