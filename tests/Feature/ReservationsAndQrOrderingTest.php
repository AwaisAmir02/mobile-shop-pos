<?php

namespace Tests\Feature;

use App\Actions\CustomerDeposits;
use App\Actions\FoodOrders;
use App\Actions\GuestOrders;
use App\Actions\ReservationReminders;
use App\Actions\TableReservations;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\NotificationType;
use App\Enums\ReservationStatus;
use App\Models\CustomerNotification;
use App\Models\FoodOrderItem;
use App\Models\ShopChannelConnection;
use App\Models\TableReservation;
use App\Services\TableQrPdfService;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FoodFixtures;
use Tests\Concerns\WhatsAppFixtures;
use Tests\TestCase;

/** Table reservations (clash check, seating, no-show, reminder) and QR ordering from the table (Food P2). */
class ReservationsAndQrOrderingTest extends TestCase
{
    use FoodFixtures, RefreshDatabase, WhatsAppFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant();
    }

    protected function book(array $data): TableReservation
    {
        return TableReservations::book($this->shop->fresh(), $data + ['name' => 'Ali', 'phone' => '03001234567', 'party_size' => 2, 'starts_at' => '2026-11-10 20:00'], $this->owner->id);
    }

    public function test_two_bookings_never_overlap_on_one_table(): void
    {
        $this->book(['dining_table_id' => $this->t1->id]);

        try {
            $this->book(['dining_table_id' => $this->t1->id, 'starts_at' => '2026-11-10 21:00']);
            $this->fail('An overlapping booking was taken.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('T1 is booked then (Ali, 8:00 pm)', $e->errors()['tableId'][0]);
        }

        // 90 minutes later the table is free again.
        $this->assertSame($this->t1->id, $this->book(['dining_table_id' => $this->t1->id, 'starts_at' => '2026-11-10 21:30'])->dining_table_id);
    }

    public function test_without_a_table_the_smallest_free_one_that_fits_is_given(): void
    {
        $this->assertSame($this->t2->id, $this->book(['party_size' => 2])->dining_table_id, 'T2 seats 2.');
        $this->assertSame($this->t1->id, $this->book(['party_size' => 2])->dining_table_id, 'T2 is taken then; T1 seats 4.');

        $this->expectException(ValidationException::class);
        $this->book(['party_size' => 6]);
    }

    public function test_seating_opens_the_tables_order_with_the_party(): void
    {
        $booking = $this->book(['dining_table_id' => $this->t1->id, 'party_size' => 3]);
        $order = TableReservations::seat($booking, $this->bilal->id, $this->owner->id);

        $this->assertSame([$this->t1->id, 3, $this->bilal->id, $booking->customer_id], [$order->dining_table_id, $order->guests, $order->waiter_id, $order->customer_id]);
        $this->assertSame([ReservationStatus::Seated, $order->id], [$booking->fresh()->status, $booking->fresh()->food_order_id]);
    }

    public function test_a_deposit_is_off_unless_switched_on_and_kept_on_a_no_show(): void
    {
        try {
            $this->book(['deposit' => 1000]);
            $this->fail('A deposit was taken with deposits off.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('deposit', $e->errors());
        }

        $this->shop->update(['reservation_deposits' => true]);
        $kept = $this->book(['deposit' => 1000]);
        $left = $this->book(['deposit' => 500, 'phone' => '03007654321', 'name' => 'Sara', 'starts_at' => '2026-11-11 20:00']);

        TableReservations::noShow($kept);
        TableReservations::cancel($left);

        $this->assertSame(0.0, CustomerDeposits::heldFor($kept->customer_id), 'Kept on the no-show.');
        $this->assertSame(500.0, CustomerDeposits::heldFor($left->customer_id), 'A cancellation leaves it with the customer.');
        $this->assertSame([ReservationStatus::NoShow, ReservationStatus::Cancelled], [$kept->fresh()->status, $left->fresh()->status]);
    }

    public function test_a_seated_bookings_deposit_comes_off_its_bill(): void
    {
        $this->shop->update(['reservation_deposits' => true]);
        $booking = $this->book(['deposit' => 400, 'dining_table_id' => $this->t1->id]);
        $order = TableReservations::seat($booking, null, $this->owner->id);
        $line = FoodOrders::addMenuItem($order, $this->fries->id, 2);

        $this->assertSame(['total' => 500.0, 'deposit' => 400.0, 'due' => 100.0], array_intersect_key(FoodOrders::preview($order->fresh(), [$line->id => 2], 0, 0, 'cash', null, false, true), ['total' => 1, 'deposit' => 1, 'due' => 1]));

        [$sale] = FoodOrders::bill($order->fresh(), [['quantities' => [$line->id => 2], 'payment_method' => 'cash']], $this->owner->id);

        $this->assertSame([500.0, 500.0, 0.0], [(float) $sale->total, $sale->amountPaid(), $sale->amountDue()]);
        $this->assertSame(0.0, CustomerDeposits::heldFor($booking->customer_id), 'Spent on the bill.');
    }

    public function test_the_reminder_goes_on_the_approved_appointment_template_once(): void
    {
        $this->shop->update(['whatsapp_messaging_enabled' => true]);
        $connection = ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'Grill WA', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->approveTemplates($connection);
        $this->fakeGraph();

        $soon = $this->book(['starts_at' => '2026-11-10 20:00']);
        $this->book(['starts_at' => '2026-11-14 20:00', 'dining_table_id' => $this->t1->id]);

        $this->assertSame(1, ReservationReminders::sendDue(app(CustomerNotifications::class)));
        $this->assertSame(0, ReservationReminders::sendDue(app(CustomerNotifications::class)));
        $this->assertNotNull($soon->fresh()->reminded_at);
        $sent = collect($this->sentBodies())->last();
        $this->assertSame('hok_appointment_reminder_v1', $sent['template']['name']);
        $this->assertSame('a table for 2', collect($sent['template']['components'][0]['parameters'])->last()['text']);
        $this->assertSame(NotificationType::AppointmentReminder, CustomerNotification::latest('id')->first()->type);
    }

    public function test_the_qr_page_takes_orders_only_while_staff_have_the_table_open(): void
    {
        $token = GuestOrders::tokenFor($this->t1);
        auth()->logout();

        $this->get('/t/'.$token)->assertOk()->assertSee('Ordering opens when staff seat you');
        $this->postJson('/t/'.$token.'/order', ['items' => [['menu_item_id' => $this->fries->id, 'quantity' => 1]]])->assertStatus(422);

        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        auth()->logout();

        $this->get('/t/'.$token)->assertOk()->assertSee('Send order')->assertSee('Zinger burger');
        $this->postJson('/t/'.$token.'/order', ['items' => [
            ['menu_item_id' => $this->zinger->id, 'quantity' => 2, 'option_ids' => [$this->optionIds('Large')[0]], 'note' => 'Less spicy'],
            ['menu_item_id' => $this->fries->id, 'quantity' => 1],
        ]])->assertOk()->assertJson(['ok' => true]);

        $lines = FoodOrderItem::where('food_order_id', $order->id)->orderBy('id')->get();
        $this->assertSame([FoodItemStatus::Pending, FoodItemStatus::Pending], $lines->pluck('status')->all());
        $this->assertSame([true, true], $lines->pluck('by_guest')->all());
        $this->assertSame(800.0, (float) $lines->first()->unit_price, 'The same add-on prices staff use.');
    }

    public function test_guest_lines_wait_for_approval_unless_the_shop_lets_them_straight_through(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        GuestOrders::place($this->t1->fresh(), [['menu_item_id' => $this->fries->id, 'quantity' => 2], ['menu_item_id' => $this->zinger->id, 'quantity' => 1, 'option_ids' => [$this->regular()]]]);

        try {
            FoodOrders::bill($order->fresh(), [['quantities' => [], 'payment_method' => 'cash']], $this->owner->id);
            $this->fail('Billed with guest lines waiting.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('approve or decline their items first', $e->errors()['shares'][0]);
        }

        FoodOrders::declineGuestItem(FoodOrderItem::where('menu_item_id', $this->zinger->id)->sole());
        $this->assertSame(1, FoodOrders::approveGuestItems($order->fresh()));
        $this->assertSame([FoodItemStatus::Sent], FoodOrderItem::where('food_order_id', $order->id)->pluck('status')->all());

        $this->shop->update(['qr_orders_need_approval' => false]);
        GuestOrders::place($this->t1->fresh(), [['menu_item_id' => $this->fries->id, 'quantity' => 1]]);
        $this->assertSame(2, FoodOrderItem::where('food_order_id', $order->id)->where('status', FoodItemStatus::Sent->value)->count(), 'Straight to the kitchen.');
    }

    public function test_a_replaced_code_or_a_shop_without_qr_ordering_finds_nothing(): void
    {
        $old = GuestOrders::tokenFor($this->t1);
        $new = GuestOrders::replaceCode($this->t1);
        auth()->logout();

        $this->get('/t/'.$old)->assertNotFound();
        $this->get('/t/'.$new)->assertOk();

        $this->shop->update(['food_dine_in' => false]);
        $this->get('/t/'.$new)->assertNotFound();
    }

    public function test_a_guest_cant_order_too_much_or_what_is_finished(): void
    {
        FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        \App\Actions\MenuItems::setAvailable($this->fries, false);

        foreach ([[['menu_item_id' => $this->zinger->id, 'quantity' => 21, 'option_ids' => [$this->regular()]]], [['menu_item_id' => $this->fries->id, 'quantity' => 1]]] as $lines) {
            try {
                GuestOrders::place($this->t1->fresh(), $lines);
                $this->fail('A guest order went through.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame(0, FoodOrderItem::count());
    }

    public function test_each_table_has_a_qr_poster(): void
    {
        $this->assertStringStartsWith('%PDF', app(TableQrPdfService::class)->render($this->t1));
        $this->get(route('food-setup.table-qr', $this->t1))->assertOk()->assertDownload('table-t1-qr.pdf');
        $this->assertNotNull($this->t1->fresh()->qr_token);
    }

    public function test_the_floor_shows_bookings_and_guest_orders_waiting(): void
    {
        $this->travelTo(now()->setTimezone('Asia/Karachi')->setTime(19, 0)->utc());
        $this->book(['dining_table_id' => $this->t2->id, 'starts_at' => now('Asia/Karachi')->addHour()->format('Y-m-d H:i'), 'name' => 'Hina']);
        FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        GuestOrders::place($this->t1->fresh(), [['menu_item_id' => $this->fries->id, 'quantity' => 1]]);

        $this->get('/food-orders')->assertOk()->assertSee('Booked 8:00 pm · Hina (2)')->assertSee('1 from the table QR to approve');
        $this->get('/reservations?date='.now('Asia/Karachi')->toDateString())->assertOk()->assertSee('Hina');
    }
}
