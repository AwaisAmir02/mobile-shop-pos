<?php

namespace Tests\Feature;

use App\Actions\CateringEvents;
use App\Actions\FoodOrders;
use App\Actions\GuestOrders;
use App\Actions\StartLedger;
use App\Actions\StoreConnections;
use App\Actions\TableReservations;
use App\Ledger\ChartOfAccounts as Chart;
use App\Ledger\LedgerPoster;
use App\Models\CateringEvent;
use App\Models\Customer;
use App\Models\LedgerAccount;
use App\Models\Shop;
use App\Models\StoreMenuMapping;
use App\Models\StoreOrder;
use App\Models\User;
use App\ReportQueries\LedgerHealthReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\FoodFixtures;
use Tests\TestCase;

/**
 * The P2 screens open and work for a restaurant that also caters, the
 * gating for other shops, the compliance wording, and every P2 money path
 * in the double-entry ledger with all health checks passing.
 */
class FoodP2ScreensTest extends TestCase
{
    use FoodFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openRestaurant('restaurant', ['business_addons' => ['catering']]);
    }

    public function test_every_p2_screen_opens_and_is_not_found_for_other_shops(): void
    {
        $event = CateringEvents::save($this->shop, ['new_name' => 'Imran', 'new_phone' => '03001234567', 'title' => 'Walima', 'event_date' => '2026-11-20', 'guests_expected' => 100], $this->owner->id);

        foreach (['/catering', '/catering/'.$event->id, '/reservations', '/printers', '/platform-orders'] as $path) {
            $this->get($path)->assertOk();
        }

        $other = Shop::create(['name' => 'Store', 'business_category' => 'kiryana']);
        $this->actingAs(User::factory()->create(['shop_id' => $other->id, 'is_owner' => true]));
        foreach (['/catering', '/reservations', '/printers', '/platform-orders'] as $path) {
            $this->get($path)->assertNotFound();
        }

        $home = Shop::create(['name' => 'Home', 'business_category' => 'home_kitchen']);
        $this->actingAs(User::factory()->create(['shop_id' => $home->id, 'is_owner' => true]));
        $this->get('/reservations')->assertNotFound();
        $this->get('/platform-orders')->assertOk();
    }

    public function test_an_event_is_quoted_confirmed_and_billed_on_its_screen(): void
    {
        Livewire::test('catering.index')->call('newEnquiry')->set('newName', 'Imran')->set('newPhone', '03001234567')->set('title', 'Walima')
            ->set('eventDate', '2026-11-20')->set('guestsExpected', '100')->call('save')->assertHasNoErrors();
        $event = CateringEvent::sole();

        Livewire::test('catering.show', ['event' => $event])
            ->call('editOption')->set('optionName', 'Menu A')->set('perHead', '1000')->set('optionItems.0.name', 'Biryani')->call('saveOption')->assertHasNoErrors()
            ->assertSee('Menu A')->assertSee('Send on WhatsApp')
            ->set('chosenOption', (string) $event->options()->first()->id)->set('guaranteed', '90')->set('deposit', '20000')->call('confirm')->assertHasNoErrors()
            ->set('finalGuests', '95')->set('instalments', '2')->set('payMethod', 'unpaid')->call('bill')->assertHasNoErrors();

        $sale = $event->fresh()->sale;
        $this->assertSame([95000.0, 20000.0, 2], [(float) $sale->total, $sale->amountPaid(), $sale->installments()->count()]);
        $this->get(route('catering.quote', $event))->assertOk()->assertDownload('quote-EV-0001.pdf');
    }

    public function test_a_booking_is_made_and_seated_on_the_reservations_screen(): void
    {
        Livewire::test('reservations.index')->call('newBooking')->set('name', 'Hina')->set('phone', '03007654321')->set('partySize', '3')
            ->set('startsAt', '2026-11-10T21:00')->call('book')->assertHasNoErrors()->assertSee('Hina');
        $booking = \App\Models\TableReservation::sole();

        Livewire::test('reservations.index', ['date' => '2026-11-10'])->call('seat', $booking->id)->assertRedirect(route('food-orders.show', $booking->fresh()->food_order_id));
    }

    public function test_guest_items_are_approved_on_the_order_screen(): void
    {
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        GuestOrders::place($this->t1->fresh(), [['menu_item_id' => $this->fries->id, 'quantity' => 2]]);

        Livewire::test('food-orders.show', ['order' => $order])->assertSee('ordered from the table\'s QR code', false)->call('approveGuests')->assertDontSee('data-guest-pending', false);

        $this->assertSame(1, $order->items()->where('status', 'sent')->count());
    }

    public function test_platform_orders_are_accepted_and_picked_up_on_their_screen(): void
    {
        $made = StoreConnections::createForKitchen($this->shop->id, 'Website', $this->owner->id);
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $made['connection']->id, 'external_sku' => 'FRY', 'menu_item_id' => $this->fries->id]);
        $order = \App\Actions\StoreOrders::receiveMapped($made['connection'], ['external_order_id' => 'W1', 'placed_at' => now()->toIso8601String(), 'customer' => ['name' => 'Hina', 'phone' => '03001234567', 'address' => 'House 4, DHA'], 'payment' => ['method' => 'cod'], 'items' => [['external_sku' => 'FRY', 'name' => 'Fries', 'quantity' => 2, 'unit_price' => '250']]], 'e1');

        Livewire::test('platform-orders.index')->assertSee('W1')->assertSee('left')->call('accept', $order->id)->call('pickedUp', $order->id);

        $this->assertNotNull($order->fresh()->sale_id);
        Livewire::test('platform-orders.index')->set('connectionName', 'App')->call('connect')->assertSee('Signing secret');
    }

    public function test_no_p2_page_claims_compliance_or_a_live_foodpanda_link(): void
    {
        $event = CateringEvents::save($this->shop, ['new_name' => 'Imran', 'title' => 'Walima', 'event_date' => '2026-11-20', 'guests_expected' => 100], $this->owner->id);
        $pages = ['/catering', '/catering/'.$event->id, '/reservations', '/printers', '/platform-orders', '/food-setup'];
        foreach ($pages as $path) {
            $this->assertNoClaims($this->get($path)->assertOk()->getContent(), $path);
        }

        $token = GuestOrders::tokenFor($this->t1);
        auth()->logout();
        foreach (['/t/'.$token, '/industries/catering-events', '/industries/food-restaurants'] as $path) {
            $this->assertNoClaims($this->get($path)->assertOk()->getContent(), $path);
        }
    }

    public function test_every_p2_money_path_posts_and_balances_with_every_health_check_passing(): void
    {
        $this->shop->forceFill(['ledger_enabled' => true, 'reservation_deposits' => true])->saveQuietly();

        if (! $this->shop->fresh()->ledger_started_at) {
            StartLedger::handle($this->shop->fresh());
        }

        // Catering: a deposit, a forfeit on another, a bill with the deposit and an instalment plan.
        $khan = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Imran', 'phone' => '03001234567']);
        $event = CateringEvents::save($this->shop, ['customer_id' => $khan->id, 'title' => 'Walima', 'event_date' => '2026-11-12', 'guests_expected' => 20], $this->owner->id);
        CateringEvents::saveOption($event, 'Menu A', 1000, [['kind' => 'dish', 'menu_item_id' => $this->zinger->id], ['kind' => 'extra', 'name' => 'Tent', 'amount' => 5000]]);
        CateringEvents::confirm($event->fresh(), $event->options()->first()->id, 20, 8000, 'cash', null, $this->owner->id);
        CateringEvents::bill($event->fresh(), 22, 0, 0, null, null, [['due_date' => '2026-12-10', 'amount' => 19000]], $this->owner->id);
        $lost = CateringEvents::save($this->shop, ['customer_id' => $khan->id, 'title' => 'Mehndi', 'event_date' => '2026-11-12', 'guests_expected' => 50], $this->owner->id);
        CateringEvents::saveOption($lost, 'Menu B', 900, []);
        CateringEvents::confirm($lost->fresh(), $lost->options()->first()->id, 50, 3000, 'cash', null, $this->owner->id);
        CateringEvents::cancel($lost->fresh(), 'Called off');

        // A reservation deposit kept on a no-show.
        $booking = TableReservations::book($this->shop->fresh(), ['name' => 'Ali', 'phone' => '03007654321', 'party_size' => 2, 'starts_at' => '2026-11-10 21:00', 'deposit' => 1000], $this->owner->id);
        TableReservations::noShow($booking);

        // A guest's QR order billed by card; a website order picked up as a cash delivery.
        $order = FoodOrders::open($this->shop, ['order_type' => 'dine_in', 'dining_table_id' => $this->t1->id], $this->owner->id);
        GuestOrders::place($this->t1->fresh(), [['menu_item_id' => $this->fries->id, 'quantity' => 2]]);
        FoodOrders::approveGuestItems($order->fresh());
        FoodOrders::bill($order->fresh(), [['quantities' => $order->items()->pluck('quantity', 'id')->all(), 'payment_method' => 'account', 'shop_account_id' => $this->meezan->id]], $this->owner->id);
        $made = StoreConnections::createForKitchen($this->shop->id, 'Website', $this->owner->id);
        StoreMenuMapping::create(['shop_id' => $this->shop->id, 'store_connection_id' => $made['connection']->id, 'external_sku' => 'FRY', 'menu_item_id' => $this->fries->id]);
        $store = \App\Actions\StoreOrders::receiveMapped($made['connection'], ['external_order_id' => 'W1', 'placed_at' => now()->toIso8601String(), 'customer' => ['name' => 'Hina', 'phone' => '03001234567', 'address' => 'House 4, DHA'], 'payment' => ['method' => 'cod'], 'shipping_amount' => '100', 'items' => [['external_sku' => 'FRY', 'name' => 'Fries', 'quantity' => 1, 'unit_price' => '250']]], 'e1');
        \App\Actions\PlatformOrders::accept($store, $this->owner->id);
        \App\Actions\PlatformOrders::pickedUp($store->fresh(), $this->owner->id);

        $user = auth()->user();
        auth()->logout();
        app(LedgerPoster::class)->drain(limit: 10000);
        $this->assertNull(DB::table('ledger_outbox')->whereNotNull('last_error')->value('last_error'));
        $this->assertSame(0, (int) DB::table('ledger_lines')->where('shop_id', $this->shop->id)->sum('amount_paise'));

        $forfeitId = LedgerAccount::withoutGlobalScopes()->where('shop_id', $this->shop->id)->where('code', Chart::FORFEITED_DEPOSITS)->value('id');
        $this->assertSame(-4000.0, round(DB::table('ledger_lines')->where('ledger_account_id', $forfeitId)->sum('amount_paise') / 100, 2), 'The cancelled event\'s 3,000 and the no-show\'s 1,000.');

        $health = new LedgerHealthReport($this->shop->fresh());
        $this->assertTrue($health->isHealthy(), json_encode(collect($health->checks())->filter(fn ($c) => abs($c['unexplained']) > ($c['tolerance'] ?? 0))->values()));
        $this->actingAs($user);
    }

    protected function assertNoClaims(string $html, string $where): void
    {
        $text = strtolower(strip_tags($html));

        foreach (['compliant', 'certified', 'certification', 'e-invoicing', 'fiscal', 'pfa approved', 'connected to foodpanda', 'foodpanda integration'] as $claim) {
            $this->assertStringNotContainsString($claim, $text, "$where says \"$claim\"");
        }
    }
}
