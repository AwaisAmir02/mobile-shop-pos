<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\Consignments;
use App\Actions\RateCards;
use App\Enums\BusinessGroup;
use App\Enums\ConsignmentStatus;
use App\Enums\SaleSource;
use App\Exceptions\UsageLimitReached;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Role;
use App\Models\ShipperAccount;
use App\Models\Shop;
use App\Models\ShopAccount;
use App\Models\User;
use App\Services\ParcelLabelPdfService;
use App\Support\MoneyFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** Booking parcels: what each costs, who pays when, tracking numbers, labels, changing and cancelling. */
class ParcelBookingTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        $this->setUpCourier();
    }

    /** @return array{float, float, float, float} delivery, fuel, COD fee, return */
    private function charges(Consignment $parcel): array
    {
        return [(float) $parcel->delivery_charge, (float) $parcel->fuel_charge, (float) $parcel->cod_fee, (float) $parcel->return_charge];
    }

    private function refused(string $key, \Closure $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail("Expected {$key} to be refused.");
    }

    public function test_the_charge_follows_zone_weight_size_fuel_and_cod(): void
    {
        // Half a kilo in Lahore: 150, 10% fuel, 1% of 3,000 COD; back again at half of 165.
        $this->assertSame([150.0, 15.0, 30.0, 82.5], $this->charges($this->book()));
        // The COD fee has a floor of 20, and there is none without COD.
        $this->assertSame([150.0, 15.0, 20.0, 82.5], $this->charges($this->book(['cod_amount' => 500])));
        $this->assertSame([150.0, 15.0, 0.0, 82.5], $this->charges($this->book(['cod_amount' => ''])));
        // Just over half a kilo is the one-kilo price; exactly one is not over one; 2.1 is one kilo and two more.
        $this->assertSame(200.0, (float) $this->book(['weight_kg' => '0.501'])->delivery_charge);
        $this->assertSame(200.0, (float) $this->book(['weight_kg' => '1'])->delivery_charge);
        $this->assertSame(400.0, (float) $this->book(['weight_kg' => '2.1'])->delivery_charge);
        $this->assertSame(300.0, (float) $this->book(['weight_kg' => '1', 'city_id' => $this->city('Karachi')->id])->delivery_charge);

        // 40 × 30 × 20 cm ÷ 5000 = 4.8 kg, more than the scale's 1 kg; a small dense box is charged by the scale.
        $big = $this->book(['weight_kg' => '1', 'length_cm' => 40, 'width_cm' => 30, 'height_cm' => 20]);
        $this->assertSame([1000, 4800, 600.0], [$big->weight_grams, $big->charged_grams, (float) $big->delivery_charge]);
        $this->assertSame(3000, $this->book(['weight_kg' => '3', 'length_cm' => 10, 'width_cm' => 10, 'height_cm' => 10])->charged_grams);
    }

    public function test_a_shipper_with_their_own_card_is_charged_by_it_and_a_changed_card_leaves_booked_parcels_alone(): void
    {
        $zone = $this->city()->courier_zone_id;
        $own = RateCards::save($this->shop->id, ['name' => 'Ali Traders'], [$zone => ['one_kg' => 120, 'extra_kg' => 60]]);
        $this->assertFalse($own->is_default);
        $this->terms(['rate_card_id' => $own->id]);

        // No half-kilo price on it: the one-kilo price.
        $parcel = $this->book();
        $this->assertSame([120.0, 0.0, 0.0, 120.0], $this->charges($parcel));
        $this->refused('city_id', fn () => $this->book(['city_id' => $this->city('Karachi')->id]));

        RateCards::save($this->shop->id, ['name' => 'Ali Traders'], [$zone => ['one_kg' => 500, 'extra_kg' => 60]], $own);
        $this->assertSame(120.0, (float) $parcel->fresh()->delivery_charge);
        $this->assertSame(500.0, (float) $this->book()->delivery_charge);

        $this->refused('card', fn () => RateCards::delete($own));
        $this->refused('card', fn () => RateCards::delete($this->card->fresh()));
    }

    public function test_an_account_parcel_is_charged_nothing_at_booking(): void
    {
        $parcel = $this->book()->fresh();
        $this->assertNull($parcel->charged_amount);
        $this->assertNull($parcel->sale_id);
        $this->assertSame(ConsignmentStatus::Booked, $parcel->status);
        $this->assertSame('Ali Traders', $parcel->sender_name);
        $this->assertSame(['booked'], $parcel->events->map(fn ($event) => $event->status->value)->all());
    }

    public function test_a_walk_in_pays_at_booking_and_cannot_send_cod(): void
    {
        $this->shop->forceFill(['sales_tax_enabled' => true, 'sales_tax_rate' => 16, 'sales_tax_card_rate' => 5])->save();
        $data = $this->walkInData(['weight_kg' => '1']);
        $this->refused('cod_amount', fn () => $this->book(['cod_amount' => 100] + $data));

        // 200 and 10% fuel, with 16% sales tax for cash.
        $parcel = $this->book($data)->fresh();
        $sale = $parcel->sale;
        $this->assertSame(SaleSource::Courier, $sale->source);
        $this->assertSame([35.2, 255.2, 0.0], [(float) $sale->tax_amount, (float) $sale->total, (float) $sale->amountDue()]);
        $this->assertSame([220.0, now()->toDateString()], [(float) $parcel->charged_amount, $parcel->charged_on->toDateString()]);

        // Into an account: the money lands there, not in the drawer.
        $account = ShopAccount::create(['shop_id' => $this->shop->id, 'name' => 'Meezan', 'provider_type' => 'bank']);
        $total = (float) $this->book($data, ['account', $account->id])->fresh()->sale->total;
        $balances = (new MoneyFlow($this->shop->id))->balances();
        $this->assertSame($total, $balances['account:'.$account->id]['balance']);
        $this->assertSame(255.2, round($balances->where('kind', 'cash')->sum('balance'), 2));
    }

    public function test_a_walk_ins_receipt_goes_only_with_its_parcel(): void
    {
        $parcel = $this->book($this->walkInData());
        $this->refused('cancelReason', fn () => CancelSale::handle($parcel->sale, $this->owner->id, 'x'));

        Consignments::cancel($parcel, $this->owner->id, 'Changed his mind');
        $parcel = $parcel->fresh();
        $this->assertSame(ConsignmentStatus::Cancelled, $parcel->status);
        $this->assertTrue($parcel->sale->isCancelled());
        $this->assertNull($parcel->charged_amount);
        $this->assertSame(0.0, round((new MoneyFlow($this->shop->id))->balances()->sum('balance'), 2));
    }

    public function test_bad_details_are_refused_field_by_field(): void
    {
        foreach ([
            ['receiver_name' => ''], ['receiver_phone' => '123'], ['receiver_address' => ''], ['city_id' => null], ['weight_kg' => '0'], ['weight_kg' => 'heavy'],
            ['pieces' => '0'], ['cod_amount' => '-5'], ['length_cm' => '10'],
        ] as $bad) {
            $this->refused(array_key_first($bad), fn () => $this->book($bad));
        }

        $theirs = Shop::create(['name' => 'Other Riders', 'business_category' => 'local_courier']);
        $this->actingAs(User::factory()->create(['shop_id' => $theirs->id, 'is_owner' => true]));
        $customer = Customer::create(['shop_id' => $theirs->id, 'name' => 'Not ours', 'phone' => '03009998888']);
        $this->actingAs($this->owner);
        $this->refused('customer_id', fn () => $this->book(['customer_id' => $customer->id]));

        $parcel = $this->book();
        $this->city()->update(['is_active' => false]);
        $this->refused('city_id', fn () => $this->book());
        // The one already going there can still be corrected.
        Consignments::update($parcel, $this->parcelData(['receiver_name' => 'Ayesha K']));
        $this->assertSame('Ayesha K', $parcel->fresh()->receiver_name);
        $this->assertSame(1, Consignment::count());
    }

    public function test_tracking_numbers_are_random_unique_and_found_however_they_are_typed(): void
    {
        $numbers = collect(range(1, 5))->map(fn () => $this->book()->tracking_number);
        $this->assertCount(5, $numbers->unique());
        $numbers->each(fn ($number) => $this->assertMatchesRegularExpression('/^CI\d{9}$/', $number));

        Volt::test('courier-setup.index')->set('trackingPrefix', 'x1')->call('saveSettings')->assertHasErrors('trackingPrefix')->set('trackingPrefix', 'ctr')->call('saveSettings')->assertHasNoErrors();
        $parcel = $this->book();
        $this->assertStringStartsWith('CTR', $parcel->tracking_number);
        $this->assertTrue(Consignments::find($this->shop->id, 'ctr '.substr($parcel->tracking_number, 3, 4).'-'.substr($parcel->tracking_number, 7))->is($parcel));

        $theirs = Shop::create(['name' => 'Other', 'business_category' => 'local_courier']);
        $this->assertNull(Consignments::find($theirs->id, $parcel->tracking_number));
    }

    public function test_a_parcel_changes_only_before_it_goes_out(): void
    {
        $parcel = $this->book();
        Consignments::update($parcel, $this->parcelData(['weight_kg' => '1', 'receiver_name' => 'Ayesha K']));
        $parcel = $parcel->fresh();
        $this->assertSame(['Ayesha K', 200.0], [$parcel->receiver_name, (float) $parcel->delivery_charge]);

        Consignments::move($parcel, ConsignmentStatus::OutForDelivery, null, null);
        $this->refused('receiver_name', fn () => Consignments::update($parcel->fresh(), $this->parcelData()));
        $this->refused('cancel', fn () => Consignments::cancel($parcel->fresh(), null, null));
        $this->refused('note', fn () => Consignments::markLost($parcel->fresh(), null, 'Fell off'));
        $this->get(route('parcels.edit', $parcel))->assertNotFound();

        // A walk-in already paid: details may change, the price may not.
        $paid = $this->book($this->walkInData());
        Consignments::update($paid, $this->walkInData(['receiver_address' => 'House 13']));
        $this->assertSame('House 13', $paid->fresh()->receiver_address);
        $this->refused('weight_kg', fn () => Consignments::update($paid->fresh(), $this->walkInData(['weight_kg' => '5'])));
    }

    public function test_the_same_move_is_never_made_twice_and_history_is_never_changed(): void
    {
        $parcel = $this->book()->fresh();
        $stale = $parcel->fresh();
        Consignments::receive($parcel, $this->owner->id);
        $this->refused('parcel', fn () => Consignments::receive($stale, $this->owner->id));
        $this->assertSame(2, $parcel->events()->count());

        $this->expectException(\LogicException::class);
        $parcel->events()->first()->update(['note' => 'Edited']);
    }

    public function test_the_plans_parcels_a_month_stop_the_next_booking_and_cancelled_ones_free_their_place(): void
    {
        $plan = Plan::create(['business_group' => BusinessGroup::Courier, 'name' => 'Small', 'price' => 3000, 'billing_interval' => 'monthly', 'features' => [], 'limits' => ['tool:parcels' => 2], 'feature_flags' => ['tool:parcels' => true], 'trial_days' => 0, 'is_active' => true]);
        $this->shop->update(['plan_id' => $plan->id]);
        $first = $this->book();
        $this->book();

        try {
            $this->book();
            $this->fail('The third parcel should be over the plan.');
        } catch (UsageLimitReached $e) {
            $this->assertStringContainsString('2 parcels a month', $e->getMessage());
        }

        Consignments::cancel($first, null, null);
        $this->book();
        $this->assertSame(2, Consignment::whereNull('cancelled_at')->count());
    }

    public function test_the_booking_screen_shows_the_charge_and_stays_ready_for_the_next_parcel(): void
    {
        $screen = Volt::test('parcels.form')
            ->set('form.receiver_name', 'Ayesha')->call('save')->assertHasErrors('form.customer_id')
            ->set('form.customer_id', (string) $this->shipper->id)->set('form.city_id', (string) $this->city()->id)->set('form.weight_kg', '0.5')->set('form.cod_amount', '3000')
            ->assertSeeInOrder(['150.00', '15.00', '30.00', 'Rs 195.00'])
            ->call('save')->assertHasErrors(['form.receiver_phone', 'form.receiver_address'])
            ->set('form.receiver_phone', '03001234567')->set('form.receiver_address', 'House 12')->call('save')->assertHasNoErrors();

        $parcel = Consignment::sole();
        $screen->assertSee($parcel->tracking_number)->assertSet('form.customer_id', (string) $this->shipper->id)->assertSet('form.receiver_name', '');

        $screen->set('walkIn', true)->set('form.sender_name', 'Bilal')->set('form.receiver_name', 'C')->set('form.receiver_phone', '03001234567')->set('form.receiver_address', 'D')
            ->set('form.city_id', (string) $this->city()->id)->set('form.weight_kg', '0.5')->assertSee('Paid now by the sender.')->call('save')->assertHasNoErrors();
        $this->assertSame(165.0, (float) Consignment::latest('id')->first()->sale->total);

        $this->get(route('parcels.edit', $parcel))->assertOk();
        Volt::test('parcels.form', ['parcel' => $parcel])->assertSet('form.weight_kg', '0.5')->set('form.contents', 'Shoes')->call('save')->assertRedirect(route('parcels.show', $parcel));
        $this->assertSame('Shoes', $parcel->fresh()->contents);
    }

    public function test_the_list_finds_scans_and_prints(): void
    {
        $parcel = $this->book(['reference' => 'A-77']);
        $other = $this->book(['receiver_name' => 'Hamza', 'city_id' => $this->city('Karachi')->id]);

        Volt::test('parcels.index')->assertSee($parcel->tracking_number)->assertSee('Hamza')
            ->set('search', 'a-77')->assertSee($parcel->tracking_number)->assertDontSee($other->tracking_number)
            ->set('search', '')->set('status', 'delivered')->assertDontSee($parcel->tracking_number)
            ->set('status', 'open')->set('scan', strtolower($parcel->tracking_number))->call('receive')->assertSet('scan', '')
            ->set('scan', 'NOPE')->call('receive')
            ->call('selectPage')->assertCount('selected', 2)->call('printLabels')->assertFileDownloaded();
        $this->assertSame(ConsignmentStatus::AtOffice, $parcel->fresh()->status);

        $this->get(route('parcels.show', $parcel))->assertOk()->assertSee('A-77')->assertSee('Rs 3,000.00');
        $this->get(route('parcels.label', $parcel))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', app(ParcelLabelPdfService::class)->output($this->shop, collect([$parcel, $other]), 'a4'));
    }

    public function test_another_couriers_parcel_is_not_found(): void
    {
        $parcel = $this->book();
        $theirs = Shop::create(['name' => 'Other', 'business_category' => 'local_courier']);
        $this->actingAs(User::factory()->create(['shop_id' => $theirs->id, 'is_owner' => true]));
        $this->get(route('parcels.show', $parcel))->assertNotFound();
        $this->get(route('parcels.label', $parcel))->assertNotFound();
        $this->get(route('parcels.index'))->assertOk()->assertDontSee($parcel->tracking_number);
    }

    public function test_a_shippers_page_holds_their_terms_and_only_setup_can_change_them(): void
    {
        $this->book();
        $this->get(route('customers.show', $this->shipper))->assertOk()->assertSeeVolt('customers.courier-terms');
        Volt::test('customers.courier-terms', ['customerId' => $this->shipper->id])->set('billing', 'monthly')->set('payoutDetails', 'Meezan 0101')
            // No WhatsApp yet, so nobody could be sent a code.
            ->set('otpRequired', true)->call('save')->assertHasErrors('otpRequired')->set('otpRequired', false)->call('save')->assertHasNoErrors();
        $account = ShipperAccount::of($this->shipper);
        $this->assertSame(['monthly', false, 'Meezan 0101'], [$account->billing->value, $account->otp_required, $account->payout_details]);

        // Someone with parcels can't be deleted from the shippers list.
        Volt::test('customers.index')->call('delete', $this->shipper->id);
        $this->assertNotNull($this->shipper->fresh());

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Booking', 'permissions' => ['parcels', 'customers']]);
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]));
        Volt::test('customers.courier-terms', ['customerId' => $this->shipper->id])->set('billing', 'cod')->call('save')->assertForbidden();
    }
}
