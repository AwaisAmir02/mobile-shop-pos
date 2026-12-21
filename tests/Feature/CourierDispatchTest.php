<?php

namespace Tests\Feature;

use App\Actions\Consignments;
use App\Actions\CourierRiders;
use App\Actions\ParcelDeliveries;
use App\Actions\RunSheets;
use App\Enums\ConsignmentStatus as Status;
use App\Enums\LimitKey;
use App\Enums\PickupStatus;
use App\Enums\RunOutcome;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Employee;
use App\Models\Pickup;
use App\Models\RunSheet;
use App\Models\Shop;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Services\RunSheetPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourier;
use Tests\TestCase;

/** Riders and their logins, run sheets, the rider's phone, proof of delivery, failed tries, returns, and pickups. */
class CourierDispatchTest extends TestCase
{
    use RefreshDatabase, RunsCourier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(7, 0));
        Storage::fake('local');
        $this->setUpCourier();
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

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('door.jpg', 40, 40);
    }

    public function test_a_riders_own_login_opens_only_their_parcels_and_is_not_a_staff_user(): void
    {
        Volt::test('courier-riders.index')->call('edit')->set('form.name', 'Kashif')->set('form.vehicle', 'CD70')
            ->set('form.login_name', 'kashif')->set('form.password', 'Rider-pass-77')->call('save')->assertHasErrors('form.login_name')
            ->set('form.login_name', '0300 7654321')->set('form.password', 'x')->call('save')->assertHasErrors('form.password')
            ->set('form.password', 'Rider-pass-77')->call('save')->assertHasNoErrors();

        $rider = CourierRider::sole();
        $login = $rider->user;
        $this->assertTrue($login->is_rider);
        $this->assertSame(['Kashif', $login->id], [$rider->employee->name, $rider->employee->user_id]);
        $this->assertSame(0, app(Entitlements::class)->usage($this->shop, LimitKey::StaffUsers));
        Volt::test('users.index')->assertDontSee('Kashif');

        foreach (['/dashboard', '/parcels', '/run-sheets', '/customers', '/settings', '/welcome', '/support'] as $page) {
            $this->actingAs($login)->get($page)->assertRedirect(route('rider.home'));
        }
        $this->actingAs($login)->get(route('rider.home'))->assertOk()->assertSee('Kashif')->assertDontSee('Back to the app');
        $this->assertFalse($login->hasAccessTo('parcels'));

        // Switched off: signed out, and the login stops.
        $this->actingAs($this->owner);
        Volt::test('courier-riders.index')->call('edit', $rider->id)->set('form.is_active', false)->call('save')->assertHasNoErrors();
        $this->actingAs($login->fresh())->get(route('rider.home'))->assertRedirect(route('login'));
    }

    public function test_the_owner_can_be_a_rider_too_and_nobody_twice(): void
    {
        $rider = $this->rider('Owner', ['login' => 'team', 'user_id' => $this->owner->id]);
        $this->assertFalse($this->owner->fresh()->is_rider);
        $this->get(route('rider.home'))->assertOk()->assertSee('Back to the app');
        $this->get('/parcels')->assertOk();

        $this->refused('user_id', fn () => $this->rider('Again', ['login' => 'team', 'user_id' => $this->owner->id]));
        $this->refused('employee_id', fn () => CourierRiders::save($this->shop, ['employee_id' => $rider->employee_id]));
        // Someone in the office who isn't a rider has no parcels page.
        $this->actingAs(User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]))->get(route('rider.home'))->assertNotFound();
    }

    public function test_removing_a_rider_takes_their_login_but_never_their_history(): void
    {
        $rider = $this->rider('Mistake', ['login' => 'own', 'login_name' => 'm@example.com', 'password' => 'Rider-pass-77']);
        CourierRiders::remove($rider);
        $this->assertSame([0, 0, 1], [CourierRider::count(), User::where('is_rider', true)->count(), Employee::count()]);

        $kashif = $this->rider('Kashif');
        RunSheets::dispatch($kashif, [$this->book()->id], null);
        $this->refused('rider', fn () => CourierRiders::remove($kashif));
    }

    public function test_parcels_are_handed_over_on_one_open_sheet_and_never_to_two_riders(): void
    {
        [$a, $b, $c] = [$this->book(), $this->book(), $this->book()];
        $kashif = $this->rider('Kashif');
        $waseem = $this->rider('Waseem');

        $screen = Volt::test('run-sheets.index')->set('scan', $a->tracking_number)->call('addScanned')->set('scan', strtolower($b->tracking_number))->call('addScanned')->set('scan', $a->tracking_number)->call('addScanned')
            ->assertCount('picked', 2)->assertSee('Rs 6,000')->call('handOver')->assertHasErrors('riderId')
            ->set('riderId', (string) $kashif->id)->call('handOver')->assertRedirect(route('run-sheets.show', RunSheet::sole()));
        $this->assertSame([Status::OutForDelivery, $kashif->id], [$a->fresh()->status, $a->fresh()->courier_rider_id]);

        $this->refused('parcels', fn () => RunSheets::dispatch($waseem, [$a->id], null));
        $screen->set('scan', $a->tracking_number)->call('addScanned')->assertCount('picked', 0);

        // More for the same rider joins the same sheet; one bad parcel stops the whole hand-over.
        RunSheets::dispatch($kashif, [$c->id], null);
        $this->assertSame([1, 3], [RunSheet::count(), RunSheet::sole()->items()->count()]);
        $d = $this->book();
        $this->refused('parcels', fn () => RunSheets::dispatch($waseem, [$d->id, $a->id], null));
        $this->assertSame(Status::Booked, $d->fresh()->status);

        $this->get(route('run-sheets.show', RunSheet::sole()))->assertOk()->assertSee('3 of 3')->assertSee('Rs 9,000');
        $this->assertStringStartsWith('%PDF', app(RunSheetPdfService::class)->render(RunSheet::sole()));
    }

    public function test_a_rider_delivers_with_a_name_and_photo_and_the_shipper_is_charged_then(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->book();
        RunSheets::dispatch($rider, [$parcel->id], $this->owner->id);

        $this->actingAs($login)->get(route('rider.home'))->assertOk()->assertSee($parcel->tracking_number)->assertSee('House 12, Gulberg')->assertSee('Rs 3,000');
        $this->postJson(route('rider.deliver', $parcel), [])->assertUnprocessable()->assertJsonValidationErrors(['received_by', 'photo']);
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'photo' => UploadedFile::fake()->create('x.pdf', 3)])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Ayesha', 'photo' => $this->photo()])->assertOk();

        $done = $parcel->fresh();
        $this->assertSame([Status::Delivered, 'Ayesha', null], [$done->status, $done->received_by, $done->run_sheet_id]);
        // 150 + 15 fuel + 30 COD fee, on the day it was delivered.
        $this->assertSame([195.0, now()->toDateString()], [(float) $done->charged_amount, $done->charged_on->toDateString()]);
        Storage::disk('local')->assertExists($done->delivery_photo_path);
        $this->assertSame(RunOutcome::Delivered, RunSheet::sole()->items()->sole()->outcome);

        // The phone lost the reply and sends it again: a success that changes nothing, and leaves no second photo.
        $events = $done->events()->count();
        $this->postJson(route('rider.deliver', $parcel), ['received_by' => 'Someone else', 'photo' => $this->photo()])->assertOk();
        $this->assertSame(['Ayesha', $events], [$parcel->fresh()->received_by, $parcel->events()->count()]);
        $this->assertCount(1, Storage::disk('local')->allFiles('parcel-proofs'));

        // The photo opens for the office only.
        $this->get(route('parcels.photo', $parcel))->assertRedirect(route('rider.home'));
        $this->actingAs($this->owner)->get(route('parcels.photo', $parcel))->assertOk();
        $this->get(route('parcels.show', $parcel))->assertOk()->assertSee('Taken by')->assertSee('Kashif');
    }

    public function test_a_rider_reaches_only_their_own_parcels(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $other = $this->rider('Waseem');
        $theirs = $this->book();
        RunSheets::dispatch($other, [$theirs->id], null);

        $this->actingAs($login)->get(route('rider.home'))->assertDontSee($theirs->tracking_number);
        foreach (['deliver', 'fail', 'hand-back', 'try-again', 'code'] as $step) {
            $this->postJson(route('rider.'.$step, $theirs), ['received_by' => 'x', 'reason' => 'refused'])->assertNotFound();
        }
        $this->assertSame(Status::OutForDelivery, $theirs->fresh()->status);
        // Nor the office, unless they are a rider.
        $this->actingAs($this->owner)->postJson(route('rider.deliver', $theirs), ['received_by' => 'x'])->assertNotFound();
    }

    public function test_a_failed_try_needs_a_reason_and_can_go_again_until_it_is_sent_back(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->book();
        $sheet = RunSheets::dispatch($rider, [$parcel->id], null);

        $this->actingAs($login);
        $this->postJson(route('rider.fail', $parcel), [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(route('rider.fail', $parcel), ['reason' => 'other'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson(route('rider.fail', $parcel), ['reason' => 'postponed', 'note' => 'after 6'])->assertOk();
        $this->assertSame([Status::Attempted, 1, null], [$parcel->fresh()->status, $parcel->fresh()->attempts, $parcel->fresh()->charged_amount]);
        $this->assertSame('Asked for another day: after 6', $parcel->events()->get()->last()->note);

        $this->get(route('rider.home'));
        $this->postJson(route('rider.try-again', $parcel))->assertOk();
        $this->assertSame([Status::OutForDelivery, 1], [$parcel->fresh()->status, $sheet->items()->whereNull('outcome')->count()]);
        $this->postJson(route('rider.fail', $parcel), ['reason' => 'refused'])->assertOk();

        // A tried parcel isn't free to cancel any more: it goes back, and the return is charged.
        $this->actingAs($this->owner);
        RunSheets::close($sheet->fresh(), $this->owner->id);
        $this->assertSame([Status::AtOffice, 2], [$parcel->fresh()->status, $parcel->fresh()->attempts]);
        $this->refused('cancel', fn () => Consignments::cancel($parcel->fresh(), null, null));

        Volt::test('parcels.show', ['parcel' => $parcel->fresh()])->set('returnReason', 'Refused twice')->call('sendBack')->assertHasNoErrors()
            ->call('handBack')->assertHasErrors('receivedBy')->set('receivedBy', 'Ali')->call('handBack')->assertHasNoErrors();
        $this->assertSame([Status::Returned, 82.5], [$parcel->fresh()->status, (float) $parcel->fresh()->charged_amount]);
    }

    public function test_returns_go_out_with_a_rider_too(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $parcel = $this->book();
        Consignments::receive($parcel, null);
        ParcelDeliveries::sendBack($parcel->fresh(), null, null);
        $sheet = RunSheets::dispatch($rider, [$parcel->id], null);
        $this->assertSame([Status::Returning, true], [$parcel->fresh()->status, $sheet->items()->sole()->is_return]);

        $this->actingAs($login)->get(route('rider.home'))->assertSee('Return to shipper')->assertSee('Ali Traders');
        // Not taken: still going back, off the rider's list, no failed delivery counted.
        $this->postJson(route('rider.fail', $parcel), ['reason' => 'not_home'])->assertOk();
        $this->assertSame([Status::Returning, 0, null], [$parcel->fresh()->status, $parcel->fresh()->attempts, $parcel->fresh()->run_sheet_id]);

        RunSheets::dispatch($rider, [$parcel->id], null);
        $this->postJson(route('rider.hand-back', $parcel), ['received_by' => 'Ali'])->assertOk();
        $this->assertSame([Status::Returned, 82.5], [$parcel->fresh()->status, (float) $parcel->fresh()->charged_amount]);
    }

    public function test_the_office_records_for_a_rider_without_a_phone_and_a_sheet_closes_only_when_all_is_known(): void
    {
        $parcels = collect(range(1, 3))->map(fn () => $this->book());
        $sheet = RunSheets::dispatch($this->rider('Kashif'), $parcels->pluck('id')->all(), null);
        [$one, $two, $three] = $sheet->items()->get()->all();

        Volt::test('run-sheets.show', ['sheet' => $sheet])
            ->call('open', $one->id, 'done')->call('done')->assertHasErrors('receivedBy')->set('receivedBy', 'Ayesha')->call('done')->assertHasNoErrors()
            ->call('open', $two->id, 'failed')->call('failed')->assertHasErrors('reason')->set('reason', 'no_cash')->call('failed')->assertHasNoErrors()
            ->call('close')->assertSet('sheet.status', $sheet->status)
            ->call('bringBack', $three->id)->call('close');

        $this->assertFalse($sheet->fresh()->isOut());
        $this->assertSame([Status::Delivered, Status::AtOffice, Status::AtOffice], $parcels->map(fn ($p) => $p->fresh()->status)->all());
        $this->assertSame([0, 1, 0], $parcels->map(fn ($p) => $p->fresh()->attempts)->all());
        $this->assertStringContainsString('recorded at the office', $parcels[0]->events()->get()->last()->note);
        $this->refused('sheet', fn () => RunSheets::close($sheet->fresh(), null));
    }

    public function test_a_delivery_recorded_by_mistake_is_undone_with_its_charge(): void
    {
        $parcel = $this->book();
        $sheet = RunSheets::dispatch($this->rider('Kashif'), [$parcel->id], null);
        ParcelDeliveries::deliver($parcel->fresh(), 'Ayesha', $this->photo(), null, null, byRider: true);

        Volt::test('parcels.show', ['parcel' => $parcel->fresh()])->call('undo')->assertHasErrors('undoReason')->set('undoReason', 'Wrong parcel')->call('undo')->assertHasNoErrors();
        $parcel = $parcel->fresh();
        $this->assertSame([Status::AtOffice, null, null, null], [$parcel->status, $parcel->charged_amount, $parcel->received_by, $parcel->delivery_photo_path]);
        $this->assertSame(RunOutcome::NotTried, $sheet->items()->sole()->outcome);
        $this->assertSame([], Storage::disk('local')->allFiles('parcel-proofs'));

        // A walk-in stays paid, whatever happens to the parcel.
        $paid = $this->book($this->walkInData());
        RunSheets::dispatch($this->rider('Waseem'), [$paid->id], null);
        ParcelDeliveries::deliver($paid->fresh(), 'C', null, null, null, byRider: false);
        $this->assertSame(165.0, (float) $paid->fresh()->charged_amount);
        ParcelDeliveries::undo($paid->fresh(), 'Mistake', null);
        $this->assertSame(165.0, (float) $paid->fresh()->charged_amount);
    }

    public function test_photos_go_after_six_months_and_the_rest_stays(): void
    {
        $rider = $this->rider('Kashif');
        [$old, $new] = [$this->book(), $this->book()];
        RunSheets::dispatch($rider, [$old->id, $new->id], null);
        ParcelDeliveries::deliver($old->fresh(), 'Ayesha', $this->photo(), null, null, byRider: true);
        $this->travel(4)->months();
        ParcelDeliveries::deliver($new->fresh(), 'Sana', $this->photo(), null, null, byRider: true);
        $this->artisan('parcels:clean-photos')->expectsOutputToContain('0 photos');

        $this->travel(3)->months();
        $path = $old->fresh()->delivery_photo_path;
        $this->artisan('parcels:clean-photos')->expectsOutputToContain('1 photo removed');
        Storage::disk('local')->assertMissing($path);
        $this->assertSame([null, 'Ayesha'], [$old->fresh()->delivery_photo_path, $old->fresh()->received_by]);
        $this->assertNotNull($new->fresh()->delivery_photo_path);
        $this->get(route('parcels.photo', $old))->assertNotFound();
        $this->get(route('parcels.show', $old))->assertOk()->assertSee('The photo was removed after 6 months.');
    }

    public function test_a_pickup_is_planned_given_to_a_rider_and_collected_on_their_phone(): void
    {
        [$rider, $login] = $this->riderWithLogin();
        $this->terms(['pickup_address' => 'Shop 4, Hall Road']);
        [$a, $b] = [$this->book(), $this->book()];

        Volt::test('pickups.index')->call('edit')->call('save')->assertHasErrors('form.customer_id')
            ->set('form.customer_id', (string) $this->shipper->id)->assertSet('form.address', 'Shop 4, Hall Road')->set('form.courier_rider_id', (string) $rider->id)
            ->set('form.pickup_date', now()->subDay()->toDateString())->call('save')->assertHasErrors('form.pickup_date')
            ->set('form.pickup_date', now()->toDateString())->set('form.expected_parcels', '5')->call('save')->assertHasNoErrors()->assertSee('Ali Traders');
        $pickup = Pickup::sole();

        $this->actingAs($login);
        Volt::test('rider.home')->call('show', 'pickups')->assertSee('Shop 4, Hall Road')->assertSee($a->tracking_number);
        $this->postJson(route('rider.collect', $pickup), ['count' => '1', 'parcels' => [$a->id, $b->id]])->assertUnprocessable();
        $this->postJson(route('rider.collect', $pickup), ['count' => '4', 'parcels' => [$a->id]])->assertOk();
        $this->postJson(route('rider.collect', $pickup), ['count' => '9', 'parcels' => [$b->id]])->assertOk();

        $this->assertSame([PickupStatus::Collected, 4], [$pickup->fresh()->status, $pickup->fresh()->collected_parcels]);
        $this->assertSame([Status::PickedUp, Status::Booked], [$a->fresh()->status, $b->fresh()->status]);
        Consignments::receive($a->fresh(), null);
        $this->assertSame(Status::AtOffice, $a->fresh()->status);
    }

    public function test_another_courier_sees_none_of_it(): void
    {
        $sheet = RunSheets::dispatch($rider = $this->rider('Kashif'), [$this->book()->id], null);
        $theirs = Shop::create(['name' => 'Other', 'business_category' => 'local_courier']);
        $this->actingAs(User::factory()->create(['shop_id' => $theirs->id, 'is_owner' => true]));
        $this->get(route('run-sheets.show', $sheet))->assertNotFound();
        $this->get(route('run-sheets.index'))->assertOk()->assertDontSee('Kashif');
        $this->get(route('courier-riders.index'))->assertOk()->assertDontSee('Kashif');
        $this->get(route('pickups.index'))->assertOk();
        $this->assertSame(1, Consignment::withoutGlobalScopes()->where('courier_rider_id', $rider->id)->count());
    }
}
