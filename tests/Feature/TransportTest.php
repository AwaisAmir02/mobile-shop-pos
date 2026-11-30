<?php

namespace Tests\Feature;

use App\Actions\FeeVouchers;
use App\Actions\TransportRoutes;
use App\Models\FeeHead;
use App\Models\FeeVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\EducationFixtures;
use Tests\TestCase;

/**
 * Transport routes (Education P2): each route's monthly fee is billed under
 * the school's one Transport head, an own amount still wins, and the child's
 * home address stays private (encrypted, staff only, never on the parent link).
 */
class TransportTest extends TestCase
{
    use EducationFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openSchool();
    }

    public function test_a_route_bills_its_fee_under_the_transport_head_and_an_own_amount_still_wins(): void
    {
        // The fixture's Transport head is adopted as the routes' head.
        $route = TransportRoutes::save($this->shop->id, ['name' => 'Route 1 Gulberg', 'monthly_fee' => 2500, 'driver_phone' => '03214567890']);
        $this->assertTrue($this->transport->fresh()->for_transport);
        $this->assertSame(1, FeeHead::where('for_transport', true)->count());

        TransportRoutes::assign($this->ali, $route->id, 'Main Market');
        TransportRoutes::assign($this->hamza, $route->id, null);
        \App\Actions\Students::setFeeOverrides($this->hamza, [$this->transport->id => 1800]);
        FeeVouchers::generate($this->shop->id, '2026-11', null, '2026-11-10', '2026-11-20', $this->owner->id);

        $lines = DB::table('sale_items')->where('fee_head_id', $this->transport->id)->pluck('unit_price', 'student_id')->map(fn ($v) => (float) $v)->all();
        $this->assertEquals([$this->ali->id => 2500.0, $this->hamza->id => 1800.0], $lines);
        $this->assertSame(6500.0 + 2500.0, FeeVoucher::where('customer_id', $this->khan->id)->firstOrFail()->total());

        // A route switched off bills nothing; neither does a child taken off it.
        $route->update(['is_active' => false]);
        TransportRoutes::assign($this->hamza, null, null);
        $december = collect(FeeVouchers::preview($this->shop->id, '2026-12', null, '2026-12-01')->flatMap(fn ($p) => $p['lines']))->where('fee_head_id', $this->transport->id);
        $this->assertEquals([$this->hamza->id => 1800.0], $december->pluck('unit_price', 'student_id')->all(), 'Only an own amount still bills transport');
    }

    public function test_a_route_with_riders_cant_be_removed(): void
    {
        $route = TransportRoutes::save($this->shop->id, ['name' => 'Route 2', 'monthly_fee' => 2000]);
        TransportRoutes::assign($this->sara, $route->id, null);

        $this->expectException(ValidationException::class);
        TransportRoutes::remove($route);
    }

    public function test_the_home_address_is_encrypted_and_never_on_the_parent_link(): void
    {
        $this->ali->forceFill(['home_address' => 'House 12, Street 4, Gulberg'])->save();

        $this->assertStringNotContainsString('Gulberg', (string) DB::table('students')->where('id', $this->ali->id)->value('home_address'));
        $this->assertSame('House 12, Street 4, Gulberg', $this->ali->fresh()->home_address);
        $this->assertArrayNotHasKey('home_address', $this->ali->fresh()->toArray());

        $url = $this->khan->ledgerUrl();
        auth()->logout();
        $this->get($url)->assertOk()->assertDontSee('Gulberg');
    }

    public function test_the_transport_screen_lists_riders_for_staff(): void
    {
        $route = TransportRoutes::save($this->shop->id, ['name' => 'Route 1 Gulberg', 'monthly_fee' => 2500]);
        $this->ali->forceFill(['home_address' => 'House 12, Gulberg'])->save();
        TransportRoutes::assign($this->ali, $route->id, 'Main Market');

        $this->get(route('transport.index'))->assertOk()->assertSee('Route 1 Gulberg')->assertSee('Main Market')->assertSee('House 12, Gulberg');
        Livewire::test('transport.index')->call('openRoute')->set('name', 'Route 3')->set('fee', '1500')->call('saveRoute')->assertHasNoErrors();
        $this->assertSame(2, \App\Models\TransportRoute::count());
    }
}
