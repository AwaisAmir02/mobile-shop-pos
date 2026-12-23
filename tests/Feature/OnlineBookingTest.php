<?php

namespace Tests\Feature;

use App\Actions\Appointments;
use App\Actions\OnlineBookings;
use App\Actions\Waitlist;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\WaitlistStatus;
use App\Http\Controllers\BookingPageController;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Shop;
use App\Models\ShopChannelConnection;
use App\Models\WaitlistEntry;
use App\Support\BookingSettings;
use App\Support\BookingSlots;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/**
 * The salon / gym public booking page and its waitlist: customers book
 * ordinary appointments themselves, a full time can be waitlisted, and a
 * cancelled or moved booking offers its place to the first person waiting.
 * The shop's day here is Wednesday 11 Nov 2026 (open 10:00 to 20:00).
 */
class OnlineBookingTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures, WhatsAppFixtures;

    private const DAY = '2026-11-11';

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('salon');
        $this->shop->forceFill(['online_booking_enabled' => true])->save();
        $this->token = BookingSettings::token($this->shop);
        $this->haircut->update(['bookable_online' => true]);
        $this->yoga->update(['bookable_online' => true, 'class_times' => ['3' => ['07:00', '18:00']]]);
    }

    /** What the page sends: the form's fields with a signed time issued a minute ago. */
    protected function form(array $fields): array
    {
        $issued = now()->timestamp - 60;

        return $fields + ['date' => self::DAY, 'name' => 'Sana', 'phone' => '0333 4445556', 'company' => '',
            'issued' => $issued, 'signature' => BookingPageController::sign($this->token, $issued)];
    }

    protected function deskBooking(string $time, int $employeeId, ?int $customerId = null): Appointment
    {
        return Appointments::book(['customer_id' => $customerId ?? $this->client->id, 'employee_id' => $employeeId, 'date' => self::DAY, 'time' => $time],
            [['service_item_id' => $this->haircut->id]], $this->shop->id, $this->owner->id);
    }

    protected function slot(string $time, $service = null): ?array
    {
        return BookingSlots::find($this->shop->fresh(), $service ?? $this->haircut, CarbonImmutable::parse(self::DAY, BookingSettings::TIMEZONE), $time);
    }

    protected function fillTen(): void
    {
        $this->deskBooking('10:00', $this->ali->id);
        $this->deskBooking('10:00', $this->sara->id, Customer::create(['shop_id' => $this->shop->id, 'name' => 'Rabia', 'phone' => '03211112223'])->id);
    }

    public function test_the_page_shows_only_bookable_services_and_is_hidden_when_off_or_for_other_trades(): void
    {
        $this->get('/b/'.$this->token)->assertOk()->assertSee('Haircut')->assertSee('Yoga class')->assertDontSee('Facial')
            ->assertHeader('Content-Security-Policy', 'frame-ancestors *');

        $this->shop->forceFill(['online_booking_enabled' => false])->save();
        $this->get('/b/'.$this->token)->assertNotFound();
        $this->get('/b/'.str_repeat('x', 32))->assertNotFound();

        $workshop = Shop::create(['name' => 'Khan Autos', 'business_category' => 'repair_workshop']);
        $workshop->forceFill(['online_booking_enabled' => true])->save();
        $this->get('/b/'.BookingSettings::token($workshop))->assertNotFound();
    }

    public function test_times_follow_hours_notice_and_staff_bookings(): void
    {
        $today = BookingSlots::forDay($this->shop, $this->haircut, CarbonImmutable::parse('2026-11-10', BookingSettings::TIMEZONE));
        // 13:00 in Karachi now, two hours' notice: the first time today is 15:00.
        $this->assertSame('15:00', $today[0]['time']);
        $this->assertSame('19:30', collect($today)->last()['time'], 'A 30 minute service still ends by 20:00');

        $this->assertSame([], BookingSlots::forDay($this->shop, $this->haircut, CarbonImmutable::parse('2026-11-15', BookingSettings::TIMEZONE)), 'Sunday is closed');

        $this->deskBooking('10:00', $this->ali->id);
        $this->assertTrue($this->slot('10:00')['open'], 'Sara is still free');
        $this->assertSame([$this->sara->id], $this->slot('10:00')['free_staff']);

        $this->deskBooking('10:00', $this->sara->id);
        $this->assertFalse($this->slot('10:00')['open']);
        $this->assertTrue($this->slot('10:30')['open']);

        $this->getJson('/b/'.$this->token.'/slots?service='.$this->haircut->id.'&date='.self::DAY)->assertOk()
            ->assertJsonPath('slots.0.time', '10:00')->assertJsonPath('slots.0.open', false)->assertJsonPath('slots.1.open', true);
    }

    public function test_a_customer_books_an_ordinary_appointment_matched_to_their_customer_record(): void
    {
        $response = $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '11:00', 'phone' => '+92 300 1234567']))
            ->assertOk()->assertJsonPath('ok', true);

        $appointment = Appointment::latest('id')->first();
        $this->assertSame(AppointmentSource::Online, $appointment->source);
        $this->assertSame($this->client->id, $appointment->customer_id, 'The same mobile number is the same customer');
        $this->assertSame(AppointmentStatus::Booked, $appointment->status);
        $this->assertNotNull($appointment->employee_id);
        $this->assertSame('2026-11-11 06:00:00', $appointment->starts_at->toDateTimeString(), 'Stored in UTC');
        $this->assertStringEndsWith('/a/'.$appointment->public_token, $response->json('link'));

        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '11:00', 'name' => 'New One', 'phone' => '03451234567']))->assertOk();
        $this->assertSame(1, Customer::where('phone', '03451234567')->count(), 'A new number is a new customer');

        $this->get($response->json('link'))->assertOk()->assertSee('Haircut')->assertSee('data-cancel', false);
        $this->postJson($response->json('link').'/cancel')->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(AppointmentStatus::Cancelled, $appointment->fresh()->status);
    }

    public function test_bots_too_fast_sends_full_times_and_bad_details_are_refused(): void
    {
        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '11:00', 'company' => 'Spam Ltd']))->assertStatus(422);

        $issued = now()->timestamp;
        $this->postJson('/b/'.$this->token.'/book', ['service' => $this->haircut->id, 'date' => self::DAY, 'time' => '11:00', 'name' => 'Sana', 'phone' => '03334445556',
            'issued' => $issued, 'signature' => BookingPageController::sign($this->token, $issued)])->assertStatus(422);

        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '11:00', 'phone' => '12345']))
            ->assertStatus(422)->assertJsonPath('field', 'phone');
        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->facial->id, 'time' => '11:00']))
            ->assertStatus(422)->assertJsonPath('field', 'service');

        $this->fillTen();
        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '10:00']))
            ->assertStatus(422)->assertJsonPath('field', 'time');
        $this->assertSame(0, Appointment::where('source', AppointmentSource::Online->value)->count());
    }

    public function test_a_cancelled_booking_offers_its_place_to_the_first_person_waiting(): void
    {
        $this->fillTen();
        $this->postJson('/b/'.$this->token.'/waitlist', $this->form(['service' => $this->haircut->id, 'time' => '11:00']))
            ->assertStatus(422)->assertJsonPath('message', 'That time is free now: book it instead.');

        $first = $this->postJson('/b/'.$this->token.'/waitlist', $this->form(['service' => $this->haircut->id, 'time' => '10:00']))->assertOk()->json('link');
        $this->postJson('/b/'.$this->token.'/waitlist', $this->form(['service' => $this->haircut->id, 'time' => '10:00']))->assertOk();
        $this->postJson('/b/'.$this->token.'/waitlist', $this->form(['service' => $this->haircut->id, 'time' => '10:00', 'name' => 'Second', 'phone' => '03009998887']))->assertOk();
        $this->assertSame(2, WaitlistEntry::count(), 'Joining twice keeps one place');

        $this->get($first)->assertOk()->assertSee('data-waitlist-waiting', false);

        Appointments::move(Appointment::where('employee_id', $this->ali->id)->first(), AppointmentStatus::Cancelled);

        [$sana, $second] = WaitlistEntry::orderBy('id')->get()->all();
        $this->assertSame(WaitlistStatus::Offered, $sana->status);
        $this->assertSame($this->ali->id, $sana->employee_id);
        $this->assertSame('2026-11-10 09:00:00', $sana->offer_expires_at->toDateTimeString(), 'Held an hour');
        $this->assertStringContainsString('not enabled', $sana->notify_error, 'No WhatsApp here: kept for staff to send by hand');
        $this->assertSame(WaitlistStatus::Waiting, $second->status);

        $this->assertFalse($this->slot('10:00')['open'], 'The held place is not open to others');
        $this->postJson('/b/'.$this->token.'/book', $this->form(['service' => $this->haircut->id, 'time' => '10:00', 'name' => 'Other', 'phone' => '03117776665']))->assertStatus(422);

        $this->get($first)->assertOk()->assertSee('data-waitlist-offer', false);
        $this->postJson($first.'/book')->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(WaitlistStatus::Booked, $sana->fresh()->status);
        $booked = $sana->fresh()->appointment;
        $this->assertSame([$this->ali->id, AppointmentSource::Online], [$booked->employee_id, $booked->source]);
        $this->postJson($first.'/book')->assertStatus(422);
    }

    public function test_an_unanswered_offer_passes_on_and_past_times_close(): void
    {
        $this->fillTen();
        $sana = Waitlist::join($this->shop, $this->haircut->id, self::DAY, '10:00', null, 'Sana', '03334445556');
        $next = Waitlist::join($this->shop, $this->haircut->id, self::DAY, '10:00', null, 'Next', '03009998887');
        $third = Waitlist::join($this->shop, $this->haircut->id, self::DAY, '10:00', null, 'Third', '03221112223');
        Appointments::move(Appointment::where('employee_id', $this->sara->id)->first(), AppointmentStatus::Cancelled);
        $this->assertSame(WaitlistStatus::Offered, $sana->fresh()->status);

        $this->travel(61)->minutes();
        $this->artisan('bookings:waitlist')->assertSuccessful();

        $this->assertSame(WaitlistStatus::Expired, $sana->fresh()->status);
        $this->assertSame(WaitlistStatus::Offered, $next->fresh()->status);

        Waitlist::remove($next->fresh());
        $this->assertSame(WaitlistStatus::Removed, $next->fresh()->status);
        $this->assertSame(WaitlistStatus::Offered, $third->fresh()->status, 'A place someone gave up goes to the next person');

        // 10:01 in Karachi: the time has started, so nothing is offered or kept any more.
        $this->travelTo('2026-11-11 05:01:00');
        $this->artisan('bookings:waitlist')->assertSuccessful();
        $this->assertSame(WaitlistStatus::Expired, $third->fresh()->status);
    }

    public function test_moving_a_booking_offers_its_old_time_and_a_message_goes_on_whatsapp(): void
    {
        $this->shop->update(['whatsapp_messaging_enabled' => true]);
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'Glow WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();

        $this->fillTen();
        $sana = Waitlist::join($this->shop, $this->haircut->id, self::DAY, '10:00', null, 'Sana', '03334445556');
        Appointments::reschedule(Appointment::where('employee_id', $this->ali->id)->first(), self::DAY, '12:00', $this->ali->id);

        $this->assertSame(WaitlistStatus::Offered, $sana->fresh()->status);
        $this->assertNull($sana->fresh()->notify_error);
        $sent = collect($this->sentBodies())->last();
        $this->assertSame('hok_waitlist_opening_v1', $sent['template']['name']);
    }

    public function test_a_class_takes_bookings_at_its_own_times_up_to_its_places(): void
    {
        $times = collect(BookingSlots::forDay($this->shop, $this->yoga, CarbonImmutable::parse(self::DAY, BookingSettings::TIMEZONE)))->pluck('time')->all();
        $this->assertSame(['07:00', '18:00'], $times);
        $this->assertSame([], BookingSlots::forDay($this->shop, $this->yoga, CarbonImmutable::parse('2026-11-12', BookingSettings::TIMEZONE)));

        foreach (['03001110001', '03001110002', '03001110003'] as $phone) {
            OnlineBookings::book($this->shop, $this->yoga->id, self::DAY, '18:00', null, 'Member', $phone);
        }

        $full = $this->slot('18:00', $this->yoga);
        $this->assertFalse($full['open']);
        $this->postJson('/b/'.$this->token.'/waitlist', $this->form(['service' => $this->yoga->id, 'time' => '18:00']))->assertOk();
        $this->assertSame(3, Appointment::whereNull('employee_id')->count());
    }

    public function test_staff_see_the_waitlist_and_set_up_the_page(): void
    {
        $this->fillTen();
        Waitlist::join($this->shop, $this->haircut->id, self::DAY, '10:00', null, 'Sana', '03334445556');
        Appointments::move(Appointment::where('employee_id', $this->ali->id)->first(), AppointmentStatus::Cancelled);
        OnlineBookings::book($this->shop, $this->haircut->id, self::DAY, '12:00', null, 'Web Client', '03451234567');

        $this->get('/online-booking')->assertOk()->assertSee('data-send-by-hand', false)->assertSee('Sana')->assertSee('Web Client')
            ->assertSee(BookingSettings::pageUrl($this->shop));
        $this->get('/appointments?date='.self::DAY)->assertOk()->assertSee('data-booked-online', false);

        Volt::test('online-booking.setup')
            ->set('hours.3.closed', true)->set('slotMinutes', '60')->set('holdMinutes', '30')->call('save')->assertHasNoErrors();
        $this->assertSame([], BookingSlots::forDay($this->shop->fresh(), $this->haircut, CarbonImmutable::parse(self::DAY, BookingSettings::TIMEZONE)));
        $this->assertSame(30, BookingSettings::for($this->shop->fresh())->holdMinutes);

        Volt::test('online-booking.setup')->set('hours.4.open', '18:00')->set('hours.4.close', '09:00')->call('save')->assertHasErrors('hours.4');

        Volt::test('online-booking.setup')->call('toggleService', $this->facial->id)
            ->call('openClassTimes', $this->yoga->id)->assertSet('classTimes.3', '07:00, 18:00')
            ->set('classTimes.1', '6:00')->call('saveClassTimes')->assertHasErrors('classTimes.1')
            ->set('classTimes.1', '06:30 19:00')->call('saveClassTimes')->assertHasNoErrors();
        $this->assertTrue($this->facial->fresh()->bookable_online);
        $this->assertSame(['06:30', '19:00'], $this->yoga->fresh()->classTimesOn(1));

        $old = $this->token;
        Volt::test('online-booking.setup')->call('newLink');
        $this->assertNotSame($old, $this->shop->fresh()->booking_token);
        $this->get('/b/'.$old)->assertNotFound();
    }

    public function test_repair_centres_have_no_booking_screens(): void
    {
        $this->shop->update(['business_category' => 'repair_workshop']);
        $this->owner->setRelation('shop', $this->shop->fresh());

        $this->get('/online-booking')->assertNotFound();
        $this->get('/online-booking/setup')->assertNotFound();
        $this->get('/b/'.$this->token)->assertNotFound();
    }
}
