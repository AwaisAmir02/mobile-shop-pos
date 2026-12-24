<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\DistributionFixtures;
use Tests\TestCase;

/**
 * Where and when an order booker booked an order: the phone's position, if
 * they allowed it, saved with a new order from My Route or the office form,
 * and shown to the owner on the order. Never required, never tracked after.
 */
class BookingLocationTest extends TestCase
{
    use DistributionFixtures, RefreshDatabase;

    protected User $rep;

    protected Customer $shopOnRoute;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->useShop('distributor');
        $this->stock(100);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Booker', 'permissions' => ['sales']]);
        $this->rep = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false, 'name' => 'Kashif']);
        $route = DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Shah Alam', 'booker_id' => $this->rep->id, 'is_active' => true]);
        $this->shopOnRoute = $this->customer(['route_id' => $route->id, 'route_sequence' => 1]);
    }

    public function test_booking_on_my_route_records_where_and_when(): void
    {
        $this->actingAs($this->rep)->get(route('my-route.index'))->assertOk();

        Livewire::actingAs($this->rep)->test('my-route.index')
            ->call('chooseCustomer', $this->shopOnRoute->id)
            ->assertSeeHtml('data-booking-location')
            ->call('add', $this->tea->id)
            ->set('location', ['lat' => '31.5820412', 'lng' => '74.3294113', 'accuracy' => '18.4'])
            ->call('book')
            ->assertHasNoErrors()
            ->assertSet('location', []);

        $order = SalesOrder::sole();
        $this->assertSame([31.5820412, 74.3294113, 18], [$order->booked_lat, $order->booked_lng, $order->booked_accuracy_m]);
        $this->assertTrue($order->booked_located_at->equalTo(now()));
        $this->assertSame('https://www.google.com/maps?q=31.5820412,74.3294113', $order->bookedMapUrl());

        $this->actingAs($this->owner)->get(route('sales-orders.show', $order))->assertOk()
            ->assertSee('Booked at')->assertSee('See on map')->assertSee('within 18 m')->assertSee('20 Nov, 1:00 pm');
    }

    public function test_no_or_a_bad_position_books_the_order_without_one(): void
    {
        Livewire::actingAs($this->rep)->test('my-route.index')
            ->call('chooseCustomer', $this->shopOnRoute->id)
            ->call('add', $this->tea->id)
            ->set('location', ['lat' => '191', 'lng' => 'x'])
            ->call('book')
            ->assertHasNoErrors();

        $order = SalesOrder::sole();
        $this->assertNull($order->booked_lat);
        $this->assertNull($order->bookedMapUrl());
        $this->actingAs($this->owner)->get(route('sales-orders.show', $order))->assertOk()->assertDontSee('See on map');
    }

    public function test_the_office_form_records_it_for_a_new_order_only(): void
    {
        Livewire::test('sales-orders.form')
            ->set('customerId', (string) $this->shopOnRoute->id)
            ->call('add', $this->tea->id)
            ->set('lines.0.quantity', '2')
            ->set('location', ['lat' => 24.86, 'lng' => 67.01, 'accuracy' => null])
            ->call('save')
            ->assertHasNoErrors();

        $order = SalesOrder::sole();
        $this->assertSame([24.86, 67.01, null], [$order->booked_lat, $order->booked_lng, $order->booked_accuracy_m]);

        // Editing later never moves where it was booked.
        Livewire::test('sales-orders.form', ['order' => $order])
            ->set('lines.0.quantity', '3')
            ->set('location', ['lat' => 33.6, 'lng' => 73.0])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(24.86, $order->fresh()->booked_lat);
    }
}
