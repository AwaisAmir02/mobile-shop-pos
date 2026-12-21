<?php

namespace Tests\Feature;

use App\Actions\CourierManifests;
use App\Actions\ParcelHubs;
use App\ReportQueries\CourierNetworkReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Courier Network N4: branches and routes compared, for head office. */
class CourierNetworkReportTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpNetwork();
    }

    public function test_branches_and_routes_add_up(): void
    {
        $slow = $this->toMultan();
        $slow->newQueryWithoutScopes()->whereKey($slow->id)->update(['created_at' => now()->subDays(6)]);
        [$one, $two] = [$this->toMultan(), $this->toMultan()];
        $trip = CourierManifests::send($this->shop->id, $this->lahore->id, $this->multan->id, [], [$one->id, $two->id], [], null);
        $this->travel(5)->hours();
        ParcelHubs::arrive($one->fresh(), $this->multan->id, null);
        CourierManifests::close($trip->fresh(), null);
        $this->deliveredBy($this->rider('Multani', ['branch_id' => $this->multan->id]), $one->fresh());

        $rows = collect((new CourierNetworkReport($this->shop->id))->rows())->keyBy('label');
        $this->assertSame(['Lahore', 'Multan'], $rows->keys()->all());
        $this->assertSame([3, 0, null, 1, 0.0], [$rows['Lahore']['booked'], $rows['Lahore']['delivered'], $rows['Lahore']['rate'], $rows['Lahore']['slow'], $rows['Lahore']['cod']]);
        $this->assertSame([0, 1, 100.0, 0.2, 3000.0], [$rows['Multan']['booked'], $rows['Multan']['delivered'], $rows['Multan']['rate'], $rows['Multan']['days'], $rows['Multan']['cod']]);
        $this->assertSame(1, $rows->sum('missing'));

        $routes = (new CourierNetworkReport($this->shop->id, 'route'))->rows();
        $this->assertSame([['label' => 'Lahore to Multan', 'trips' => 1, 'parcels' => 2, 'hours' => 5.0, 'open' => 0, 'missing' => 1]], $routes);
        $this->assertSame([], (new CourierNetworkReport($this->shop->id, 'route', '2020-01-01', '2020-01-31'))->rows());
    }

    public function test_the_screen_is_head_offices(): void
    {
        $this->toMultan();
        $this->get(route('reports.index'))->assertOk()->assertSee('data-report-card="reports.courier-network"', false);
        $this->get(route('reports.courier-network'))->assertOk()->assertSee('Lahore');
        Volt::test('reports.courier-network')->set('by', 'route')->assertSee('No trips in this period')->set('by', 'branch')->call('exportExcel')->assertFileDownloaded();
        $this->actingAs($this->branchStaff($this->multan, ['reports', 'parcels']))->get(route('reports.courier-network'))->assertForbidden();
        $this->get(route('reports.index'))->assertOk()->assertDontSee('data-report-card="reports.courier-network"', false);
        $this->shop->update(['business_category' => 'local_courier']);
        $this->actingAs($this->owner->fresh())->get(route('reports.courier-network'))->assertNotFound();
    }
}
