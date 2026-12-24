<?php

namespace Tests\Feature;

use App\Actions\AmcContracts;
use App\Actions\CancelSale;
use App\Actions\JobCards;
use App\Enums\AmcStanding;
use App\Enums\JobCardStatus;
use App\Models\AmcContract;
use App\Models\Customer;
use App\Models\JobCard;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/** Annual maintenance contracts: sold on a bill, jobs under them bill covered parts at nothing, visits counted. */
class AmcContractsTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('repair_workshop');
    }

    protected function contract(array $input = []): AmcContract
    {
        return AmcContracts::save($input + [
            'customer_id' => $this->client->id, 'unit_kind' => 'ac', 'unit_label' => 'Haier 1.5 ton', 'unit_details' => ['serial' => 'HR-77', 'junk' => 'x'],
            'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'visits_included' => 2, 'covers' => ['labour', 'visit'], 'price' => 12000,
        ], $this->shop->id);
    }

    /** Sells the contract through the register, on credit. */
    protected function billContract(AmcContract $contract): Sale
    {
        Livewire::withQueryParams(['amc' => $contract->id])->test('sales.create')
            ->assertSet('customerId', (string) $this->client->id)
            ->call('completeSale')->assertHasNoErrors();

        return Sale::findOrFail($contract->fresh()->sale_id);
    }

    protected function jobUnder(AmcContract $contract): JobCard
    {
        $job = JobCards::open(['customer_id' => $this->client->id, 'amc_contract_id' => $contract->id, 'site_visit' => true, 'site_address' => 'DHA', 'visit_charge' => 500],
            [['kind' => 'ac', 'label' => 'Haier 1.5 ton', 'details' => ['serial' => 'HR-77']]], $this->shop->id, $this->owner->id);

        return JobCards::saveLines($job, [
            ['kind' => 'part', 'product_id' => $this->shampoo->id, 'quantity' => 1, 'unit_price' => 1000],
            ['kind' => 'labour', 'description' => 'Service', 'quantity' => 1, 'unit_price' => 1500, 'employee_id' => $this->ali->id],
        ]);
    }

    protected function billJob(JobCard $job): Sale
    {
        Livewire::withQueryParams(['job_card' => $job->id])->test('sales.create')->call('completeSale')->assertHasNoErrors();

        return Sale::findOrFail($job->fresh()->sale_id);
    }

    public function test_a_contract_covers_nothing_until_billed_then_is_active(): void
    {
        $contract = $this->contract();
        $this->assertSame(['serial' => 'HR-77'], $contract->unit_details);
        $this->assertSame(AmcStanding::NotBilled, $contract->standing());
        $this->assertNull(AmcContracts::coverFor($this->jobUnder($contract)));

        $sale = $this->billContract($contract);
        $this->assertSame('12000.00', (string) $sale->total);
        $this->assertSame(AmcStanding::Active, $contract->fresh()->standing());
    }

    public function test_a_job_under_an_active_contract_bills_covered_lines_at_nothing(): void
    {
        $contract = $this->contract();
        $this->billContract($contract);

        $sale = $this->billJob($this->jobUnder($contract));

        // Labour 1,500 and the 500 visit are covered; the 1,000 part is not.
        $this->assertSame('1000.00', (string) $sale->total);
        $this->assertStringContainsString($contract->number(), $sale->items()->where('line_kind', 'service')->first()->product_name);
        $this->assertSame(1, $contract->fresh()->visitsUsed());
    }

    public function test_parts_are_covered_when_the_contract_says_so(): void
    {
        $contract = $this->contract(['covers' => ['labour', 'visit', 'parts']]);
        $this->billContract($contract);

        $this->assertSame('0.00', (string) $this->billJob($this->jobUnder($contract))->total);
        $this->assertSame(9, (int) $this->shampoo->fresh()->stock_quantity);
    }

    public function test_used_up_and_expired_contracts_charge_in_full(): void
    {
        $contract = $this->contract(['visits_included' => 1]);
        $this->billContract($contract);
        $this->billJob($this->jobUnder($contract));
        $this->assertSame(AmcStanding::UsedUp, $contract->fresh()->standing());
        $this->assertSame('3000.00', (string) $this->billJob($this->jobUnder($contract))->total);

        $this->travelTo(now()->addYear());
        $this->assertSame(AmcStanding::Expired, $contract->fresh()->standing());
    }

    public function test_its_bill_cant_be_cancelled_once_jobs_were_billed_under_it(): void
    {
        $contract = $this->contract();
        $sale = $this->billContract($contract);
        $jobSale = $this->billJob($this->jobUnder($contract));

        try {
            CancelSale::handle($sale, $this->owner->id, 'refund');
            $this->fail('Cancelled a contract bill with jobs billed under it.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cancelReason', $e->errors());
        }

        CancelSale::handle($jobSale, $this->owner->id, 'wrong');
        $this->assertSame(0, $contract->fresh()->visitsUsed());
        CancelSale::handle($sale->fresh(), $this->owner->id, 'refund');
        $this->assertSame(AmcStanding::NotBilled, $contract->fresh()->standing());
    }

    public function test_a_job_cant_use_another_customers_contract_and_billed_price_is_locked(): void
    {
        $contract = $this->contract();
        $other = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Other']);

        try {
            JobCards::open(['customer_id' => $other->id, 'amc_contract_id' => $contract->id], [['kind' => 'ac', 'label' => 'X']], $this->shop->id, null);
            $this->fail('Used another customer\'s contract.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amcContractId', $e->errors());
        }

        $this->billContract($contract);
        $terms = ['customer_id' => $this->client->id, 'unit_kind' => 'ac', 'unit_label' => 'Haier 1.5 ton', 'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'covers' => ['labour']];
        AmcContracts::save($terms + ['price' => 12000], $this->shop->id, $contract->fresh());
        $this->assertSame(['labour'], $contract->fresh()->covers);

        $this->expectException(ValidationException::class);
        AmcContracts::save($terms + ['price' => 9000], $this->shop->id, $contract->fresh());
    }

    public function test_only_an_unbilled_contract_can_be_cancelled(): void
    {
        $contract = $this->contract();
        $this->billContract($contract);

        $this->expectException(ValidationException::class);
        AmcContracts::cancel($contract->fresh());
    }

    public function test_screens_open_raise_a_job_and_renew(): void
    {
        $contract = $this->contract();
        $this->get(route('amc-contracts.index', ['filter' => 'not_billed', 'q' => 'HR-77']))->assertOk()->assertSee($contract->number());
        $this->get(route('amc-contracts.show', $contract))->assertOk()->assertSee('data-bill-amc', false);

        Livewire::withQueryParams(['amc' => $contract->id])->test('job-cards.create')
            ->assertSet('customerId', (string) $this->client->id)->assertSet('amcContractId', (string) $contract->id)
            ->assertSet('items.0.label', 'Haier 1.5 ton')
            ->call('save')->assertHasNoErrors();
        $this->assertSame($contract->id, JobCard::latest('id')->first()->amc_contract_id);
        $this->assertSame(JobCardStatus::Received, JobCard::latest('id')->first()->status);

        Livewire::withQueryParams(['renew' => $contract->id])->test('amc-contracts.form')
            ->assertSet('startsOn', '2027-11-01')->assertSet('endsOn', '2028-10-31')->assertSet('price', '12000')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(2, AmcContract::count());

        Volt::test('amc-contracts.form')->set('customerId', (string) $this->client->id)->set('unitLabel', 'Gen')->set('covers', [])
            ->call('save')->assertHasErrors('covers');
    }

    public function test_a_salon_has_no_contracts(): void
    {
        $this->openServiceShop('salon');
        $this->get(route('amc-contracts.index'))->assertNotFound();
    }
}
