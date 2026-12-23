<?php

namespace Tests\Feature;

use App\Actions\JobCards;
use App\Models\Customer;
use App\Models\JobCard;
use App\Models\JobCardItem;
use App\Models\Shop;
use App\Support\UnitHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/** Repair workshops: every job done on one unit, found by its serial, chassis or registration number. */
class JobCardUnitHistoryTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('repair_workshop');
    }

    protected function jobFor(array $details, string $kind = 'appliance', ?Customer $customer = null, array $fields = []): JobCard
    {
        return JobCards::open(['customer_id' => ($customer ?? $this->client)->id, 'technician_id' => $this->ali->id, 'warranty_days' => 30] + $fields, [
            ['kind' => $kind, 'label' => 'Dawlance fridge', 'details' => $details, 'problem' => 'Not cooling'],
        ], $this->shop->id, $this->owner->id);
    }

    /** @return array<string, array{array<string, string>, string, ?string}> */
    public static function refs(): array
    {
        return [
            'serial' => [['serial' => ' 4521-k887/10 '], 'appliance', '4521K88710'],
            'chassis before registration' => [['reg_no' => 'LEB-1234', 'chassis_no' => 'cd70 99812'], 'bike', 'CD7099812'],
            'registration only' => [['reg_no' => 'leb 1234'], 'bike', 'LEB1234'],
            'no number' => [['make_model' => 'Dawlance 9188'], 'appliance', null],
        ];
    }

    #[DataProvider('refs')]
    public function test_a_unit_is_known_by_its_own_number_cleaned_up(array $details, string $kind, ?string $expected): void
    {
        $this->assertSame($expected, $this->jobFor($details, $kind)->items->first()->unit_ref);
    }

    public function test_editing_a_units_serial_moves_it_to_the_new_number(): void
    {
        $job = $this->jobFor(['serial' => 'AAA111']);
        $item = $job->items->first();

        JobCards::update($job, ['customer_id' => $this->client->id], [['id' => $item->id, 'kind' => 'appliance', 'label' => 'Dawlance fridge', 'details' => ['serial' => 'BBB-222']]]);

        $this->assertSame('BBB222', $item->fresh()->unit_ref);
    }

    public function test_history_lists_every_job_on_the_unit_newest_first_whoever_brought_it(): void
    {
        $first = $this->jobFor(['serial' => 'SN-500']);
        $other = $this->jobFor(['serial' => 'SN-999']);
        $newOwner = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Bilal', 'phone' => '03111111111']);
        $this->travelTo(now()->addDays(40));
        $second = $this->jobFor(['serial' => 'sn 500'], customer: $newOwner);

        $history = UnitHistory::for($this->shop->id, 'Sn500');

        $this->assertSame([$second->id, $first->id], $history->pluck('id')->all());
        $this->assertSame('Bilal', $history->first()->customer->name);
        $this->assertSame('Not cooling', $history->first()->matchedItem->problem);
        $this->assertNotContains($other->id, $history->pluck('id')->all());
    }

    public function test_another_shops_unit_with_the_same_serial_is_never_shown(): void
    {
        $mine = $this->jobFor(['serial' => 'SN-500']);
        $otherShop = Shop::create(['name' => 'Other Workshop', 'business_category' => 'repair_workshop']);
        JobCardItem::withoutGlobalScopes()->create(['shop_id' => $otherShop->id, 'job_card_id' => $mine->id, 'kind' => 'appliance', 'label' => 'Not mine', 'details' => ['serial' => 'SN500']]);

        $this->assertSame([$mine->id], UnitHistory::for($this->shop->id, 'SN500')->pluck('id')->all());
    }

    public function test_the_job_card_counts_earlier_jobs_and_links_to_the_history(): void
    {
        $this->jobFor(['serial' => 'SN-500']);
        $this->jobFor(['serial' => 'SN-500']);
        $latest = $this->jobFor(['serial' => 'SN-500']);
        $fresh = $this->jobFor(['serial' => 'NEW-1']);

        $this->get(route('job-cards.show', $latest))->assertOk()
            ->assertSee('data-unit-history="SN500"', false)
            ->assertSee('History: 2 earlier jobs');
        $this->get(route('job-cards.show', $fresh))->assertOk()->assertSee('History: first visit');
    }

    public function test_the_history_screen_finds_the_unit_and_shows_a_running_warranty(): void
    {
        $old = $this->jobFor(['serial' => 'SN-500']);
        $old->forceFill(['warranty_until' => now()->addDays(10)->toDateString()])->save();
        $this->jobFor(['serial' => 'SN-500']);

        Volt::test('job-cards.history')
            ->set('serial', 'sn-500')
            ->assertSee($old->number())
            ->assertSee('2 jobs')
            ->assertSee('data-unit-warranty', false)
            ->set('serial', 'NOPE')
            ->assertSee('data-unit-empty', false);

        $this->get(route('job-cards.history', ['serial' => 'SN500']))->assertOk()->assertSee($old->number());
        $this->get(route('job-cards.index'))->assertOk()->assertSee('data-unit-history-link', false);
    }

    public function test_only_repair_workshops_have_the_history_screen(): void
    {
        $salon = Shop::create(['name' => 'Salon', 'business_category' => 'salon']);
        $this->owner->forceFill(['shop_id' => $salon->id])->save();

        $this->actingAs($this->owner->fresh())->get(route('job-cards.history'))->assertNotFound();
    }
}
