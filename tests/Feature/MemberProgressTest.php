<?php

namespace Tests\Feature;

use App\Actions\MemberProgress;
use App\Models\BodyMeasurement;
use App\Models\Employee;
use App\Models\Shop;
use App\Models\WorkoutPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/** Gym and personal-training member progress: measurements over time, the change since the first, workout plans. */
class MemberProgressTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('gym');
    }

    public function test_measurements_show_the_change_since_the_first_reading(): void
    {
        MemberProgress::saveMeasurement($this->client, ['measured_on' => '2026-09-01', 'weight_kg' => '82.5', 'waist_cm' => '96']);
        MemberProgress::saveMeasurement($this->client, ['measured_on' => '2026-10-01', 'weight_kg' => '80']);
        MemberProgress::saveMeasurement($this->client, ['measured_on' => '2026-11-01', 'weight_kg' => '78.4', 'waist_cm' => '91']);

        $rows = BodyMeasurement::where('customer_id', $this->client->id)->orderBy('measured_on')->get();
        $changes = MemberProgress::changes($rows);

        $this->assertSame(-4.1, $changes['weight_kg']['change']);
        $this->assertSame(-5.0, $changes['waist_cm']['change']);
        $this->assertArrayNotHasKey('chest_cm', $changes);
    }

    public function test_a_measurement_needs_at_least_one_value_and_no_future_date(): void
    {
        foreach ([['measured_on' => '2026-11-01'], ['measured_on' => '2027-01-01', 'weight_kg' => '80'], ['measured_on' => '2026-11-01', 'body_fat_pct' => '95']] as $input) {
            try {
                MemberProgress::saveMeasurement($this->client, $input);
                $this->fail('Accepted '.json_encode($input));
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, BodyMeasurement::count());
    }

    public function test_the_newest_started_plan_is_current_and_earlier_ones_are_kept(): void
    {
        MemberProgress::savePlan($this->client, ['title' => 'Base', 'starts_on' => '2026-09-01', 'workout' => 'Mon: squats 3x10']);
        $new = MemberProgress::savePlan($this->client, ['title' => 'Cut', 'starts_on' => '2026-11-01', 'workout' => 'Mon: run 5k', 'diet' => 'No sugar', 'employee_id' => $this->sara->id]);
        MemberProgress::savePlan($this->client, ['title' => 'Next month', 'starts_on' => '2026-12-01', 'workout' => 'Later']);

        $this->assertSame($new->id, MemberProgress::currentPlan($this->client)->id);
        $this->assertSame(3, WorkoutPlan::count());

        $url = MemberProgress::shareUrl($new->fresh('trainer'), $this->client, 'Iron Gym');
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $url);
        $this->assertStringContainsString(rawurlencode('trainer Sara'), $url);
        $this->assertStringContainsString(rawurlencode('No sugar'), $url);
    }

    public function test_a_trainer_from_another_shop_is_refused(): void
    {
        $other = Shop::create(['name' => 'Other', 'business_category' => 'gym']);
        $theirs = Employee::withoutGlobalScopes()->create(['shop_id' => $other->id, 'name' => 'X', 'rate' => 1, 'joined_on' => '2026-01-01']);

        $this->expectException(ValidationException::class);
        MemberProgress::savePlan($this->client, ['title' => 'P', 'starts_on' => '2026-11-01', 'workout' => 'W', 'employee_id' => $theirs->id]);
    }

    public function test_the_panel_records_and_charts_progress_on_the_client_page(): void
    {
        $panel = Volt::test('customers.progress', ['customerId' => $this->client->id]);
        $panel->call('editMeasurement')->set('measure.measured_on', '2026-10-01')->set('measure.weight_kg', '81')->call('saveMeasurement')->assertHasNoErrors();
        $panel->call('editMeasurement')->set('measure.weight_kg', '')->call('saveMeasurement')->assertHasErrors('measure.weight_kg');
        $panel->set('measure.weight_kg', '79.5')->call('saveMeasurement')->assertHasNoErrors()
            ->assertSee('data-weight-chart', false)->assertSee('1.5 kg');

        $panel->call('editPlan')->set('plan.title', 'Cut')->set('plan.workout', 'Run')->set('plan.employee_id', (string) $this->ali->id)
            ->call('savePlan')->assertHasNoErrors()->assertSee('data-share-plan', false);

        $this->get(route('customers.show', $this->client))->assertOk()->assertSee('data-member-progress', false);
    }

    public function test_a_salon_has_no_progress_panel(): void
    {
        $this->openServiceShop('salon');

        $this->get(route('customers.show', $this->client))->assertOk()->assertDontSee('data-member-progress', false);
        Volt::test('customers.progress', ['customerId' => $this->client->id])->assertStatus(404);
    }
}
