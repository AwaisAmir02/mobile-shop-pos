<?php

namespace Tests\Feature;

use App\Actions\CodDeposits;
use App\Actions\Consignments;
use App\Actions\CourierBags;
use App\Actions\CourierManifests;
use App\Enums\ManifestStatus;
use App\Enums\ShopScreen;
use App\Models\CodRemittance;
use App\Models\CourierBag;
use App\Models\CourierManifest;
use App\Models\ShopAccount;
use App\Services\CourierBagTagPdfService;
use App\Services\CourierManifestPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** The network's screens: packing, sending and receiving by scan, the branch cash tab, and what each branch may see. */
class CourierHubScreensTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpNetwork();
    }

    public function test_a_parcel_goes_from_lahore_to_multan_by_scanner(): void
    {
        [$one, $two, $loose] = [$this->toMultan(), $this->toMultan(), $this->toMultan()];
        Consignments::receive($one, null);
        $this->get(route('parcel-hubs.index'))->assertOk()->assertSee('You are working at')->assertSee('To Multan');

        Volt::test('parcel-hubs.index', ['tab' => 'bags'])->call('show', 'bags')->call('startBag')->assertHasErrors('bagTo')->set('bagTo', (string) $this->multan->id)->call('startBag')->assertRedirect();
        $bag = CourierBag::sole();
        // Many at once, one of them unknown.
        Volt::test('parcel-hubs.bag', ['bag' => $bag])->set('scan', $one->tracking_number.' NOPE123 '.strtolower($two->tracking_number))->call('scanParcel')
            ->assertSee('No parcel has the number NOPE123')->assertSee($two->tracking_number.' is in')->set('seal', 'S-77')->call('sealBag')->assertSee('Sealed')->call('tag')->assertFileDownloaded($bag->number.'.pdf');
        $this->assertStringStartsWith('%PDF', app(CourierBagTagPdfService::class)->render($bag->fresh()));

        Volt::test('parcel-hubs.index')->call('show', 'trips')->set('scan', $bag->number)->call('load')->set('scan', $loose->tracking_number)->call('load')->assertSee('Loose parcels')
            ->set('driver', 'Akram')->call('send')->assertHasErrors('toBranch')->set('toBranch', (string) $this->multan->id)->call('send')->assertRedirect();
        $trip = CourierManifest::sole();
        $this->assertSame(3, $trip->parcel_count);
        $this->assertStringStartsWith('%PDF', app(CourierManifestPdfService::class)->render($trip));
        $this->get(route('parcel-hubs.trip', $trip))->assertOk()->assertSee('Whoever is at Multan scans it in there')->assertDontSee('data-close-trip', false);

        $this->actingAs($this->branchStaff($this->multan));
        $this->get(route('parcel-hubs.index'))->assertOk()->assertSee($trip->number())->assertDontSee('Switch branch at the top');
        Volt::test('parcel-hubs.trip', ['manifest' => $trip])->set('scan', $bag->number)->call('arrive')->assertSee('Open it to scan its parcels out')->call('close')->assertSee('Missing');
        $this->assertSame(ManifestStatus::Short, $trip->fresh()->status);
        $this->get(route('parcel-hubs.index', ['tab' => 'missing']))->assertOk()->assertSee($loose->tracking_number);
        $this->get(route('parcels.show', $loose))->assertOk()->assertSee('Missing since')->assertSee('Receive at Office');
        Volt::test('parcel-hubs.bag', ['bag' => $bag->fresh()])->call('open')->set('scan', $one->tracking_number.' '.$two->tracking_number)->call('scanParcel')->assertSee('Emptied');

        // Ready for Multan's riders, and not for Lahore's.
        Volt::test('run-sheets.index')->assertSee($one->tracking_number);
        $this->actingAs($this->owner);
        $this->workingAt($this->lahore);
        Volt::test('run-sheets.index')->assertDontSee($one->tracking_number)->set('scan', $one->tracking_number)->call('addScanned')->assertSet('picked', []);
        // The Parcels screen's scan box takes it in as well: here it finds the missing one.
        Volt::test('parcels.index')->set('scan', $loose->tracking_number)->call('receive');
        $this->assertNull($loose->fresh()->missing_since);
    }

    public function test_a_lost_bag_and_an_unwanted_one(): void
    {
        $bag = CourierBags::start($this->shop->id, $this->lahore->id, $this->multan->id, null);
        Volt::test('parcel-hubs.bag', ['bag' => $bag])->assertSee('Need It', false)->call('discard')->assertSee('Not used');
        $bag = CourierBags::start($this->shop->id, $this->lahore->id, $this->multan->id, null);
        CourierBags::add($bag, $parcel = $this->toMultan(), null);
        CourierManifests::close(CourierManifests::send($this->shop->id, $this->lahore->id, $this->multan->id, [CourierBags::seal($bag, null)->id], [], [], null), null);
        Volt::test('parcel-hubs.bag', ['bag' => $bag->fresh()])->call('markLost')->assertHasErrors('note')->set('note', 'Van robbed')->call('markLost')->assertHasNoErrors();
        $this->assertSame('lost', $parcel->fresh()->status->value);
    }

    public function test_a_branch_sends_its_cash_and_head_office_counts_it_in(): void
    {
        $rider = $this->rider('Multani', ['branch_id' => $this->multan->id]);
        $parcel = $this->deliveredBy($rider, $this->toMultan());
        CodDeposits::take($rider, [$parcel->id], ['counted' => 3000], ['cash', null], null);
        ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Karachi drawer', 'provider_type' => 'Cash', 'branch_id' => $this->karachi->id]);
        $staff = $this->branchStaff($this->multan);

        $this->actingAs($staff)->get(route('cod.index', ['tab' => 'shippers']))->assertOk()->assertDontSee('data-cod-shippers', false)->assertSee('Branch cash');
        Volt::test('cod.index')->assertDontSee('Owed to shippers')->assertDontSee('Paid out');
        $this->get(route('cod.pay', $this->shipper))->assertForbidden();
        $this->get(route('shipper-invoices.index'))->assertForbidden();
        Volt::test('cod.index')->call('show', 'branches')->assertSee('3,000.00')->call('openSend')->set('otherCash', '250')->assertSee('3,250.00')->call('sendCash')->assertHasNoErrors()->assertSee('On its way');
        $remittance = CodRemittance::sole();
        Volt::test('cod.index')->call('show', 'branches')->call('openReceive', $remittance->id)->set('counted', '3250')->call('receiveCash')->assertHasErrors('counted');

        $this->actingAs($this->owner);
        Volt::test('cod.index')->call('show', 'shippers')->assertSee('Not at head office yet')->assertDontSee('Pay Shipper');
        Volt::test('cod.index')->call('show', 'branches')->assertSee('Count In')->call('openReceive', $remittance->id)->assertDontSee('Karachi drawer')->set('counted', '3200')->call('receiveCash')->assertHasNoErrors()->assertSee('50.00 short');
        Volt::test('cod.index')->call('show', 'shippers')->assertSee('Pay Shipper');

        // Multan sees its own drawer, 50 short, and nobody else's.
        $this->actingAs($staff);
        Volt::test('cash-balances.index')->assertSee('Cash · Multan')->assertDontSee('Cash · Lahore')->assertDontSee('Karachi drawer')->call('openCount', 'cash:'.$this->lahore->id)->set('countedAmount', '5')->call('saveCount')->assertHasErrors('countedAmount');
    }

    public function test_setup_says_which_branch_delivers_where_and_who_a_shipper_belongs_to(): void
    {
        $city = $this->city('Quetta');
        Volt::test('courier-setup.index')->call('editCity', $city->id)->set('cityDelivery', 'own')->set('cityBranch', (string) $this->karachi->id)->call('saveCity')->assertHasNoErrors()->assertSee('Karachi delivers');
        $this->assertSame($this->karachi->id, $city->fresh()->branch_id);
        Volt::test('customers.courier-terms', ['customerId' => $this->shipper->id])->set('branchId', (string) $this->multan->id)->call('save')->assertHasNoErrors();
        $this->assertSame($this->multan->id, \App\Models\ShipperAccount::of($this->shipper)->branch_id);
        Volt::test('courier-riders.index')->call('edit')->set('form.name', 'Sukkuri')->set('form.login', 'none')->set('form.branch_id', (string) $this->karachi->id)->call('save')->assertHasNoErrors()->assertSee('Karachi');
    }

    public function test_only_a_network_with_the_tool_and_a_permission_opens_hubs(): void
    {
        $this->assertContains(ShopScreen::ParcelHubs, ShopScreen::grouped($this->shop)['Courier']);
        $this->actingAs($this->branchStaff($this->multan, ['parcels']))->get(route('parcel-hubs.index'))->assertForbidden();
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSee('Hubs &amp; Bags', false);

        $this->shop->update(['business_category' => 'local_courier']);
        $this->actingAs($this->owner->fresh())->get(route('parcel-hubs.index'))->assertNotFound();
        $this->get(route('dashboard'))->assertDontSee('Hubs &amp; Bags', false);
        $this->assertNotContains(ShopScreen::ParcelHubs, ShopScreen::grouped($this->shop->fresh())['Courier']);
        $this->get(route('cod.index'))->assertOk()->assertDontSee("show('branches')", false);
        $this->get(route('shipper-invoices.index'))->assertOk();
    }
}
