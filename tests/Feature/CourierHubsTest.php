<?php

namespace Tests\Feature;

use App\Actions\Consignments;
use App\Actions\CourierAreas;
use App\Actions\CourierBags;
use App\Actions\CourierManifests;
use App\Actions\ParcelDeliveries;
use App\Actions\ParcelHubs;
use App\Actions\RunSheets;
use App\Enums\BagStatus;
use App\Enums\ConsignmentStatus as Status;
use App\Enums\ManifestStatus;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\ConsignmentEvent;
use App\Models\CourierBag;
use App\Models\CourierManifest;
use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Parcels between a network's branches: in bags and loose, scanned at every handover, and what happens to the ones that don't turn up. */
class CourierHubsTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpNetwork();
    }

    private function refused(string $key, \Closure $action): string
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors(), json_encode($e->errors()));

            return $e->errors()[$key][0];
        }

        $this->fail("Expected {$key} to be refused.");
    }

    /** @param  list<Consignment>  $parcels */
    private function sealedBag(array $parcels, Branch $from, Branch $to): CourierBag
    {
        $bag = CourierBags::start($this->shop->id, $from->id, $to->id, $this->owner->id);

        foreach ($parcels as $parcel) {
            CourierBags::add($bag, $parcel, $this->owner->id);
        }

        return CourierBags::seal($bag, 'S-1');
    }

    private function trip(Branch $from, Branch $to, array $bags, array $parcels = []): CourierManifest
    {
        return CourierManifests::send($this->shop->id, $from->id, $to->id, collect($bags)->pluck('id')->all(), collect($parcels)->pluck('id')->all(), ['vehicle' => 'LES-1234', 'driver' => 'Akram'], $this->owner->id);
    }

    private function scan(string $number, Branch $at): string
    {
        return ParcelHubs::scan($this->shop, $number, $at->id, $this->owner->id)['message'];
    }

    /** @return array{0: Status, 1: ?int} */
    private function place(Consignment $parcel): array
    {
        $parcel = $parcel->fresh();

        return [$parcel->status, $parcel->branchHoldingIt()];
    }

    public function test_a_booking_knows_the_branch_that_delivers_it_and_a_changed_city_takes_its_parcels_along(): void
    {
        $parcel = $this->toMultan();
        $this->assertSame([$this->lahore->id, $this->multan->id], [$parcel->branch_id, $parcel->destination_branch_id]);
        $this->assertSame($this->lahore->id, $this->book(['city_id' => $this->city('Quetta')->id])->destination_branch_id, 'No branch chosen: head office.');

        $city = $this->city('Multan');
        CourierAreas::saveCity($this->shop->id, 'Multan', $city->courier_zone_id, 'own', true, $city, $this->karachi->id);
        $this->assertSame($this->karachi->id, $parcel->fresh()->destination_branch_id);

        $other = Shop::create(['name' => 'Other', 'business_category' => 'courier_network']);
        $theirs = Branch::withoutGlobalScopes()->firstOrCreate(['shop_id' => $other->id, 'is_main' => true], ['name' => 'Main']);
        $this->refused('cityBranch', fn () => CourierAreas::saveCity($this->shop->id, 'Multan', $city->courier_zone_id, 'own', true, $city->fresh(), $theirs->id));
    }

    public function test_a_bag_goes_through_two_branches_on_one_scan_each_and_every_parcel_comes_out_at_the_end(): void
    {
        [$one, $two] = [$this->book(['city_id' => $this->city('Karachi')->id]), $this->book(['city_id' => $this->city('Karachi')->id])];
        $bag = $this->sealedBag([$one, $two], $this->lahore, $this->karachi);
        $this->assertStringContainsString('in bag', $this->refused('scan', fn () => $this->scan($one->tracking_number, $this->multan)));

        $trip = $this->trip($this->lahore, $this->multan, [$bag]);
        $this->assertSame([2, ManifestStatus::OnTheWay], [$trip->parcel_count, $trip->status]);
        $this->assertSame([Status::InTransit, null], $this->place($one));

        $this->assertStringContainsString('on its way to Karachi', $this->scan($bag->number, $this->multan));
        $this->assertSame([ManifestStatus::Arrived, BagStatus::Sealed], [$trip->fresh()->status, $bag->fresh()->status]);
        $this->assertSame([Status::InTransit, $this->multan->id], $this->place($one));
        $this->refused('scan', fn () => $this->scan($bag->number, $this->multan));

        $this->trip($this->multan, $this->karachi, [$bag->fresh()]);
        $this->refused('bag', fn () => CourierBags::open($bag->fresh(), $this->karachi->id, null));
        $this->assertStringContainsString('Open it', $this->scan($bag->number, $this->karachi));

        CourierBags::open($bag->fresh(), $this->karachi->id, null);
        $this->assertStringContainsString('ready to go out in Karachi', CourierBags::scanOut($bag->fresh(), $one->tracking_number, null));
        $this->refused('scan', fn () => CourierBags::scanOut($bag->fresh(), $one->tracking_number, null));
        $this->assertSame(BagStatus::Opening, $bag->fresh()->status);
        CourierBags::scanOut($bag->fresh(), strtolower($two->tracking_number), null);

        $this->assertSame(BagStatus::Emptied, $bag->fresh()->status, 'The last parcel out empties it.');
        $this->assertSame([Status::AtOffice, $this->karachi->id], $this->place($two));
        $this->assertNull($two->fresh()->courier_bag_id);
        $this->assertGreaterThanOrEqual(6, ConsignmentEvent::where('consignment_id', $one->id)->count(), 'Every handover is on its history.');
    }

    public function test_what_is_not_on_the_vehicle_is_missing_until_someone_scans_it(): void
    {
        [$bagged, $loose, $here] = [$this->toMultan(), $this->toMultan(), $this->toMultan()];
        $bag = $this->sealedBag([$bagged], $this->lahore, $this->multan);
        $trip = $this->trip($this->lahore, $this->multan, [$bag], [$loose, $here]);
        $this->scan($here->tracking_number, $this->multan);
        $this->refused('note', fn () => Consignments::markLost($loose->fresh(), null, 'Fell off'));

        $this->assertSame(2, CourierManifests::close($trip, $this->owner->id));
        $this->assertSame(ManifestStatus::Short, $trip->fresh()->status);
        $this->assertNotNull($loose->fresh()->missing_since);
        $this->assertNotNull($bagged->fresh()->missing_since);

        // Found at another branch altogether: it is there, no longer missing, and the trip has only the bag open.
        $this->scan($loose->tracking_number, $this->karachi);
        $this->assertSame([Status::AtOffice, $this->karachi->id], $this->place($loose));
        $this->assertNull($loose->fresh()->missing_since);
        $this->assertSame(ManifestStatus::Short, $trip->fresh()->status);

        $this->refused('note', fn () => CourierBags::markLost($bag->fresh(), null, ''));
        CourierBags::markLost($bag->fresh(), $this->owner->id, 'Van robbed');
        $this->assertSame([Status::Lost, BagStatus::Lost], [$bagged->fresh()->status, $bag->fresh()->status]);
    }

    public function test_a_missing_bag_that_turns_up_closes_its_trip_and_goes_on(): void
    {
        $parcel = $this->toMultan();
        $bag = $this->sealedBag([$parcel], $this->lahore, $this->multan);
        $trip = $this->trip($this->lahore, $this->multan, [$bag]);
        CourierManifests::close($trip, null);
        $this->scan($bag->number, $this->multan);

        $this->assertSame([ManifestStatus::Arrived, BagStatus::Sealed], [$trip->fresh()->status, $bag->fresh()->status]);
        $this->assertNull($bag->fresh()->missing_since);
        $this->assertSame([Status::InTransit, $this->multan->id], $this->place($parcel));
    }

    public function test_a_parcel_not_in_the_bag_when_it_is_opened_is_missing_and_one_not_on_its_list_is_taken_in(): void
    {
        [$in, $gone, $extra] = [$this->toMultan(), $this->toMultan(), $this->toMultan()];
        Consignments::receive($extra, null);
        $bag = $this->sealedBag([$in, $gone], $this->lahore, $this->multan);
        $this->trip($this->lahore, $this->multan, [$bag]);
        $this->scan($bag->number, $this->multan);
        CourierBags::open($bag->fresh(), $this->multan->id, null);
        CourierBags::scanOut($bag->fresh(), $in->tracking_number, null);
        $this->assertStringContainsString('wasn\'t on this bag\'s list', CourierBags::scanOut($bag->fresh(), $extra->tracking_number, null));
        $this->assertSame([Status::AtOffice, $this->multan->id], $this->place($extra));

        $this->assertSame(1, CourierBags::finish($bag->fresh(), null));
        $this->assertNotNull($gone->fresh()->missing_since);
        Consignments::markLost($gone->fresh(), null, 'Never found');
        $this->assertSame([Status::Lost, null], [$gone->fresh()->status, $gone->fresh()->missing_since]);
    }

    public function test_a_bag_changes_only_before_it_leaves_and_a_trip_that_never_left_puts_everything_back(): void
    {
        [$one, $two] = [$this->toMultan(), $this->toMultan()];
        $bag = CourierBags::start($this->shop->id, $this->lahore->id, $this->multan->id, null);
        $this->refused('seal', fn () => CourierBags::seal($bag, null));
        CourierBags::add($bag, $one, null);
        $this->refused('scan', fn () => CourierBags::add($bag, $one->fresh(), null));
        $this->refused('bag', fn () => CourierBags::discard($bag));
        // In a bag, it can't be changed, given to a rider, sent back or put in another.
        $this->assertFalse($one->fresh()->isStillOurs());
        $this->refused('parcels', fn () => RunSheets::dispatch($this->rider('Kashif'), [$one->id], null));
        $this->refused('returnReason', fn () => ParcelDeliveries::sendBack($one->fresh(), null, null));
        $this->refused('scan', fn () => CourierBags::add(CourierBags::start($this->shop->id, $this->lahore->id, $this->karachi->id, null), $one->fresh(), null));

        CourierBags::takeOut($bag, $one->fresh(), null);
        CourierBags::add($bag, $one->fresh(), null);
        CourierBags::seal($bag, null);
        CourierBags::unseal($bag->fresh());
        CourierBags::add($bag->fresh(), $two, null);
        $bag = CourierBags::seal($bag->fresh(), null);
        $loose = $this->toMultan();

        $trip = $this->trip($this->lahore, $this->multan, [$bag], [$loose]);
        CourierManifests::cancel($trip, null);
        $this->assertSame([ManifestStatus::Cancelled, BagStatus::Sealed], [$trip->fresh()->status, $bag->fresh()->status]);
        $this->assertSame([[Status::AtOffice, $this->lahore->id], [Status::AtOffice, $this->lahore->id]], [$this->place($two), $this->place($loose)]);
        CourierBags::unseal($bag->fresh());

        $trip = $this->trip($this->lahore, $this->multan, [], [$loose]);
        $this->scan($loose->tracking_number, $this->multan);
        $this->refused('manifest', fn () => CourierManifests::cancel($trip->fresh(), null));
    }

    public function test_a_parcel_going_back_travels_home_to_the_branch_that_booked_it(): void
    {
        $parcel = $this->toMultan();
        $this->trip($this->lahore, $this->multan, [], [$parcel]);
        $this->scan($parcel->tracking_number, $this->multan);
        ParcelDeliveries::sendBack($parcel->fresh(), 'Refused', null);
        $this->assertSame($this->lahore->id, ParcelHubs::goesTo($parcel->fresh()));

        $bag = $this->sealedBag([$parcel->fresh()], $this->multan, $this->lahore);
        $this->trip($this->multan, $this->lahore, [$bag]);
        $this->assertSame([Status::Returning, null], $this->place($parcel));
        $this->scan($bag->number, $this->lahore);
        CourierBags::open($bag->fresh(), $this->lahore->id, null);
        $this->assertStringContainsString('give it back to Ali Traders', CourierBags::scanOut($bag->fresh(), $parcel->tracking_number, null));
        $this->assertSame([Status::Returning, $this->lahore->id], $this->place($parcel));
        $this->assertSame(Status::Returned, ParcelDeliveries::handBack($parcel->fresh(), 'Ali', null)->status);
    }

    public function test_a_rider_takes_only_what_is_at_their_branch(): void
    {
        $rider = $this->rider('Multani', ['branch_id' => $this->multan->id]);
        $this->assertSame([$this->multan->id, $this->multan->id], [$rider->branch_id, $rider->employee->branch_id]);

        $parcel = $this->toMultan();
        Consignments::receive($parcel, null);
        $this->assertStringContainsString('last scanned at Lahore', $this->refused('parcels', fn () => RunSheets::dispatch($rider, [$parcel->id], null)));
        // Turns up at Multan without a trip: taken in all the same, and its history says so.
        $this->scan($parcel->tracking_number, $this->multan);
        $this->assertStringContainsString('without being on a trip', ConsignmentEvent::where('consignment_id', $parcel->id)->latest('id')->first()->note);

        $sheet = RunSheets::dispatch($rider, [$parcel->id], null);
        $this->assertSame($this->multan->id, $sheet->branch_id);
        $this->assertStringContainsString('with a rider', $this->refused('scan', fn () => $this->scan($parcel->tracking_number, $this->lahore)));
        $this->refused('branch_id', fn () => \App\Actions\CourierRiders::save($this->shop, ['name' => 'Multani', 'branch_id' => $this->karachi->id], $rider->fresh()));
    }

    public function test_a_branch_sees_its_own_parcels_and_head_office_sees_all(): void
    {
        [$forMultan, $forKarachi] = [$this->toMultan(), $this->book(['city_id' => $this->city('Karachi')->id])];
        $this->rider('Multani', ['branch_id' => $this->multan->id]);
        $this->rider('Lahori');
        $this->assertSame(2, Consignment::count());

        $this->actingAs($this->branchStaff($this->multan));
        $this->assertSame([$forMultan->id], Consignment::pluck('id')->all());
        $this->assertSame(['Multani'], \App\Models\CourierRider::get()->map->name()->all());
        // Whoever has it in their hand can still scan it.
        $this->scan($forKarachi->tracking_number, $this->multan);
        $this->assertSame(2, Consignment::count());
    }

    public function test_a_local_courier_has_no_hubs(): void
    {
        $this->shop->update(['business_category' => 'local_courier']);
        app()->forgetScopedInstances();
        $parcel = $this->book();
        $this->assertNull($parcel->destination_branch_id);
        Consignments::receive($parcel, null);
        $this->assertSame([Status::AtOffice, null], [$parcel->fresh()->status, $parcel->fresh()->current_branch_id]);
        $this->refused('scan', fn () => Consignments::receive($parcel->fresh(), null));
    }
}
