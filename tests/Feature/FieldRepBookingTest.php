<?php

namespace Tests\Feature;

use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Role;
use App\Models\SalesOrder;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\DistributionFixtures;
use Tests\TestCase;

/**
 * My Route › Book: an order booker on their phone sees only the routes they
 * book, and books the same SalesOrder the office form makes.
 */
class FieldRepBookingTest extends TestCase
{
    use DistributionFixtures, RefreshDatabase;

    protected User $rep;

    protected DeliveryRoute $mine;

    protected DeliveryRoute $theirs;

    protected Customer $onMine;

    protected Customer $onTheirs;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->useShop('distributor');
        $this->stock(100);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Booker', 'permissions' => ['sales']]);
        $this->rep = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false, 'name' => 'Kashif']);
        $other = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]);

        $this->mine = DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Shah Alam', 'booker_id' => $this->rep->id, 'is_active' => true]);
        $this->theirs = DeliveryRoute::create(['shop_id' => $this->shop->id, 'name' => 'Ichra', 'booker_id' => $other->id, 'is_active' => true]);
        $this->onMine = $this->customer(['name' => 'Bilal', 'business_name' => 'Bilal Store', 'route_id' => $this->mine->id, 'route_sequence' => 1]);
        $this->onTheirs = $this->customer(['name' => 'Hamza', 'business_name' => 'Hamza Traders', 'route_id' => $this->theirs->id, 'route_sequence' => 1]);
    }

    public function test_the_rep_sees_only_the_routes_they_book(): void
    {
        $this->actingAs($this->rep)->get(route('my-route.index'))
            ->assertOk()
            ->assertSee('Bilal Store')
            ->assertDontSee('Hamza Traders')
            ->assertDontSee('Ichra');

        Livewire::actingAs($this->rep)->test('my-route.index')
            ->call('chooseCustomer', $this->onTheirs->id)
            ->assertNotFound();

        Livewire::actingAs($this->rep)->test('my-route.index')
            ->set('routeId', (string) $this->theirs->id)
            ->assertDontSee('Hamza Traders');
    }

    public function test_booking_on_the_phone_makes_the_same_order_as_the_office(): void
    {
        Livewire::actingAs($this->rep)->test('my-route.index')
            ->call('chooseCustomer', $this->onMine->id)
            ->call('book')
            ->assertHasErrors('lines')
            ->set('search', 'Tea')
            ->assertSee('Tea 950g')
            ->call('add', $this->tea->id)
            ->call('add', $this->tea->id)
            ->call('step', 0, 1)
            ->assertSeeHtml('data-route-total')
            ->set('note', 'Before Friday')
            ->call('book')
            ->assertHasNoErrors()
            ->assertSet('customerId', '')
            ->assertSee('Booked');

        $order = SalesOrder::sole();
        $this->assertSame(SalesOrderStatus::Booked, $order->status);
        $this->assertSame($this->onMine->id, $order->customer_id);
        $this->assertSame($this->rep->id, $order->booker_id);
        $this->assertSame($this->mine->id, $order->route_id);
        $this->assertSame('Before Friday', $order->note);
        $this->assertSame('2026-11-21', $order->delivery_date->toDateString());
        $this->assertSame(3.0, (float) $order->lines->sole()->quantity);
        $this->assertSame(4200.0, (float) $order->estimated_total, 'three at the customer\'s trade price');

        $this->actingAs($this->owner)->get(route('sales-orders.show', $order))->assertOk()->assertSee('Kashif');
    }

    public function test_the_owner_sees_every_route_and_books_as_the_routes_booker(): void
    {
        $this->actingAs($this->owner)->get(route('my-route.index'))->assertOk()->assertSee('Ichra')->assertSee('Shah Alam');

        Livewire::actingAs($this->owner)->test('my-route.index')
            ->set('routeId', (string) $this->theirs->id)
            ->assertSee('Hamza Traders')
            ->call('chooseCustomer', $this->onTheirs->id)
            ->call('add', $this->tea->id)
            ->call('book')
            ->assertHasNoErrors();

        $this->assertSame($this->theirs->booker_id, SalesOrder::sole()->booker_id);
    }

    public function test_a_rep_with_no_route_is_told_so_and_other_trades_have_no_screen(): void
    {
        $this->mine->update(['booker_id' => null]);
        $this->actingAs($this->rep)->get(route('my-route.index'))->assertOk()->assertSee('No route is given to you');

        $this->actingAs($this->rep)->get(route('sales-orders.index'))->assertOk()->assertSee(route('my-route.index'), false);

        $retail = Shop::create(['name' => 'Libas', 'business_category' => 'clothing']);
        $owner = User::factory()->create(['shop_id' => $retail->id, 'is_owner' => true]);
        $this->actingAs($owner)->get(route('my-route.index'))->assertNotFound();
        $this->actingAs($owner)->get(route('dashboard'))->assertDontSee(route('my-route.index'), false);
    }
}
