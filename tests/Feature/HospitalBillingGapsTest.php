<?php

namespace Tests\Feature;

use App\Actions\Admissions;
use App\Actions\CancelSale;
use App\Actions\CreateStockIn;
use App\Actions\EmergencyArrivals;
use App\Actions\HealthSetup;
use App\Actions\HospitalSetup;
use App\Actions\MedicationOrders;
use App\Actions\Opd;
use App\Actions\Visits;
use App\Actions\WardSupply;
use App\Enums\EmergencyOutcome;
use App\Enums\ShopScreen;
use App\Models\Admission;
use App\Models\Bed;
use App\Models\MedicationOrder;
use App\Models\MedicationSupply;
use App\Models\Product;
use App\Models\Vendor;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\HealthFixtures;
use Tests\TestCase;

/**
 * Bills a hospital used to miss: the emergency visit (its own fee, or on the
 * running bill once admitted) and medicines sent from the dispensary for an
 * admitted patient's medicine chart. Fixture time: 10 Nov 2026, 08:00 UTC.
 */
class HospitalBillingGapsTest extends TestCase
{
    use HealthFixtures, RefreshDatabase;

    protected Bed $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openClinic('hospital', ['owner_clinical_access' => true]);
        $ward = HospitalSetup::saveWard($this->shop->id, 'Medical', null);
        $this->bed = HospitalSetup::addRoom($ward, 'General', 3000, 2)->beds()->orderBy('id')->first();
    }

    public function test_taking_an_er_patient_opens_their_visit_and_the_er_fee_is_billed(): void
    {
        HospitalSetup::saveCharges($this->shop, '800', []);
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'walk_in', 'complaint' => 'Fever'], $this->owner);
        EmergencyArrivals::see($arrival, $this->ayesha->employee_id, $this->owner);
        $visit = $arrival->fresh()->visit;

        $this->assertNotNull($visit);
        $this->assertSame([$this->ayesha->employee_id, 'Fever'], [$visit->employee_id, $visit->complaint]);
        $this->assertSame(800.0, Visits::fee($visit));

        // Taken again by another doctor: the same visit, now theirs.
        EmergencyArrivals::see($arrival->fresh(), $this->ayesha->employee_id, $this->owner);
        $this->assertSame(1, Visit::count());

        $sale = Visits::bill($visit->fresh(), [], 0, 800, 'cash', null, $this->owner);
        $this->assertSame(800.0, (float) $sale->total);
        $this->assertStringStartsWith(Opd::EMERGENCY, $sale->items()->first()->product_name);
    }

    public function test_without_an_er_fee_the_doctors_fee_is_used_and_a_patient_who_left_unseen_is_billed_too(): void
    {
        $arrival = EmergencyArrivals::log($this->bilal, ['arrival_mode' => 'walk_in'], $this->owner);
        EmergencyArrivals::close($arrival, EmergencyOutcome::Lama, null, $this->owner);

        Livewire::test('emergency.index')->call('openErBill', $arrival->id)->assertSet('billingVisitId', $arrival->fresh()->visit_id)
            ->set('billPaid', '0')->call('bill')->assertHasNoErrors();
        $visit = $arrival->fresh()->visit;
        $this->assertNotNull($visit->sale_id);
        $this->assertSame(0.0, Visits::fee($visit), 'No doctor took them and no ER fee is set');

        $this->get(route('emergency.index'))->assertOk()->assertSee('data-er-billed', false);
    }

    public function test_an_admitted_er_patients_bill_goes_on_the_running_bill(): void
    {
        HospitalSetup::saveCharges($this->shop, '800', []);
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'rescue'], $this->owner);
        EmergencyArrivals::see($arrival, $this->ayesha->employee_id, $this->owner);
        $admission = Admissions::admit($this->asad, $this->bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner);

        $visit = $arrival->fresh()->visit;
        $this->assertSame($admission->id, Visits::admissionFor($visit)?->id);
        $sale = Visits::bill($visit, [], 0, 800, 'cash', null, $this->owner);
        $this->assertSame([$admission->id, 0.0], [$sale->admission_id, (float) $sale->amount_paid], 'Paid at discharge, not at the ER desk');
    }

    public function test_the_er_bill_button_is_for_the_desk_only(): void
    {
        $arrival = EmergencyArrivals::log($this->asad, ['arrival_mode' => 'walk_in'], $this->owner);
        $nurse = $this->staffUser([ShopScreen::HealthClinical]);
        $this->actingAs($nurse);
        $this->passSecondStep($nurse);

        Livewire::test('emergency.index')->call('openErBill', $arrival->id)->assertForbidden();
    }

    public function test_the_dispensary_sends_ward_stock_onto_the_running_bill_and_a_cancelled_bill_is_shown_as_not_sent(): void
    {
        [$admission, $order] = $this->stockedOrder();
        $this->assertSame(2, WardSupply::suggested($order), 'Twice a day: two doses in the next 24 hours');

        $this->expectRefusal(fn () => WardSupply::supply($admission, [$order->id => 0], $this->owner), 'at least one');
        $sale = WardSupply::supply($admission, [$order->id => 4], $this->owner);
        $this->assertSame([$admission->id, 120.0, 0.0], [$sale->admission_id, (float) $sale->total, (float) $sale->amount_paid]);
        $this->assertSame(46.0, (float) $order->product->fresh()->stock_quantity);
        $this->assertSame(4.0, (float) WardSupply::supplied(collect([$order]))->get($order->id));

        CancelSale::handle($sale->fresh(), $this->owner->id, 'Wrong patient');
        $this->assertNotNull(MedicationSupply::sole()->cancelled_at);
        $this->assertSame(0.0, (float) WardSupply::supplied(collect([$order]))->get($order->id, 0));
    }

    public function test_the_ward_orders_tab_lists_running_stocked_orders_and_sends_them(): void
    {
        [$admission, $order] = $this->stockedOrder();

        $this->get(route('dispensary.index', ['show' => 'ward']))->assertOk()->assertSee('data-ward-supply="'.$admission->id.'"', false);
        Livewire::test('dispensary.ward-orders')->call('open', $admission->id)->assertSet('quantities.'.$order->id, '2')
            ->call('send')->assertHasNoErrors();
        $this->assertSame(2.0, (float) MedicationSupply::sole()->quantity);

        $this->get(route('admissions.chart', $admission))->assertOk()->assertSee('Sent from the dispensary: 2');
    }

    public function test_a_discharged_patient_gets_no_ward_supply(): void
    {
        [$admission, $order] = $this->stockedOrder();
        $admission->forceFill(['status' => 'discharged'])->save();

        $this->expectRefusal(fn () => WardSupply::supply($admission->fresh(), [$order->id => 1], $this->owner), 'discharged');
    }

    /** @return array{0: Admission, 1: MedicationOrder} */
    protected function stockedOrder(): array
    {
        HealthSetup::startDispensary($this->shop);
        $product = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Ceftriaxone 1g', 'unit' => 'piece', 'price' => 30,
            'cost_price' => 20, 'stock_quantity' => 0, 'details' => ['category' => 'Medicines']]);
        $vendor = Vendor::create(['shop_id' => $this->shop->id, 'name' => 'Pharma Dist']);
        CreateStockIn::handle([['product_id' => $product->id, 'quantity' => 50, 'cost_price' => 20, 'selling_price' => 30, 'expiry_date' => '2027-12-31']],
            $vendor->id, 'paid', null, '2026-11-01', null, $this->owner->id);

        $admission = Admissions::admit($this->asad, $this->bed->id, $this->ayesha->employee_id, null, null, null, 0, null, null, $this->owner);
        $order = MedicationOrders::write($admission->fresh(), ['product_id' => $product->id, 'medicine' => 'Ceftriaxone', 'dose' => '1 g', 'route' => 'iv',
            'frequency' => 'bd', 'starts_at' => '2026-11-10 13:00', 'employee_id' => $this->ayesha->employee_id], $this->owner);

        return [$admission->fresh(), $order];
    }

    protected function expectRefusal(callable $attempt, string $message): void
    {
        try {
            $attempt();
            $this->fail('It should have been refused: '.$message);
        } catch (ValidationException $e) {
            $this->assertStringContainsStringIgnoringCase($message, collect($e->errors())->flatten()->implode(' '));
        }
    }
}
