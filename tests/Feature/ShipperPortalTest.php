<?php

namespace Tests\Feature;

use App\Actions\CodDeposits;
use App\Actions\ShipperAccess;
use App\Actions\ShipperInvoices;
use App\Actions\ShipperPayouts;
use App\Enums\ShopStatus;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\ShipperApiToken;
use App\Models\ShipperLogin;
use App\Models\Shop;
use App\Support\BatchExpiry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Volt;
use Tests\Concerns\RunsCourierNetwork;
use Tests\TestCase;

/** Courier Network N3: a shipper signs in to its courier's portal and sees its own parcels and money, and nothing else. */
class ShipperPortalTest extends TestCase
{
    use RefreshDatabase, RunsCourierNetwork;

    private string $code;

    private ShipperLogin $login;

    private Customer $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpNetwork();
        $this->code = ShipperAccess::portalCode($this->shop);
        $this->login = ShipperAccess::saveLogin($this->shipper, ['name' => 'Ali', 'login' => '0300 111 2222', 'password' => 'ali-parcels']);
        $this->other = Customer::create(['shop_id' => $this->shop->id, 'name' => 'Sana', 'business_name' => 'Sana Store', 'phone' => '03009998888']);
    }

    private function signIn(string $login = '03001112222', string $password = 'ali-parcels'): void
    {
        Auth::guard('web')->logout();
        $this->post(route('shipper.sign-in', $this->code), ['login' => $login, 'password' => $password])->assertRedirect(route('shipper.parcels', $this->code));
    }

    public function test_a_shipper_signs_in_with_a_phone_typed_any_way_and_sees_only_its_own_parcels(): void
    {
        $mine = $this->book(['reference' => 'A-1']);
        $theirs = $this->book(['customer_id' => $this->other->id, 'receiver_name' => 'Hidden Person']);
        $this->assertSame('city-riders', $this->code);
        $this->get(route('shipper.parcels', $this->code))->assertRedirect(route('shipper.login', $this->code));

        $this->signIn('+92 300 1112222');
        $this->get(route('shipper.parcels', $this->code))->assertOk()->assertSee('Ali Traders')->assertSee($mine->tracking_number)->assertDontSee($theirs->tracking_number)->assertDontSee('Hidden Person');
        $this->get(route('shipper.parcels', [$this->code, 'q' => 'A-1']))->assertOk()->assertSee($mine->tracking_number);
        $this->get(route('shipper.parcels', [$this->code, 'q' => $theirs->tracking_number]))->assertOk()->assertSee('No parcel matches');
        $this->get(route('shipper.parcel', [$this->code, $mine->tracking_number]))->assertOk()->assertSee('House 12, Gulberg')->assertSee('waiting to be collected');
        $this->get(route('shipper.parcel', [$this->code, $theirs->tracking_number]))->assertNotFound();
        $this->assertNotNull($this->login->fresh()->last_login_at);

        // It opens no staff screen.
        $this->get(route('dashboard'))->assertRedirect();
        $this->post(route('shipper.logout', $this->code))->assertRedirect(route('shipper.login', $this->code));
        $this->get(route('shipper.parcels', $this->code))->assertRedirect(route('shipper.login', $this->code));
    }

    public function test_its_money_is_its_own_with_statements_to_open(): void
    {
        $bank = ['cash', null];
        $rider = $this->rider('Lahori');
        $parcel = $this->deliveredBy($rider, $this->book());
        $sanas = $this->deliveredBy($rider, $this->book(['customer_id' => $this->other->id, 'cod_amount' => '7777']));
        $this->book(['cod_amount' => '1200']);
        $this->signIn();
        $this->get(route('shipper.money', $this->code))->assertOk()->assertSeeInOrder(['Ready to be paid to you', 'Rs 0.00', 'not at the office yet', 'Rs 3,000.00', 'Still to collect', 'Rs 1,200.00'])->assertDontSee('7,777');

        CodDeposits::take($rider, [$parcel->id, $sanas->id], ['counted' => 10777], $bank, null);
        $payout = ShipperPayouts::pay($this->shipper, [$parcel->id], [], $bank, null);
        $hers = ShipperPayouts::pay($this->other, [$sanas->id], [], $bank, null);
        $this->get(route('shipper.money', $this->code))->assertOk()->assertSee($payout->number())->assertDontSee($hers->number());
        $this->get(route('shipper.payout', [$this->code, $payout->id]))->assertOk()->assertDownload($payout->number().'.pdf');
        $this->get(route('shipper.payout', [$this->code, $hers->id]))->assertNotFound();

        $this->terms(['billing' => 'monthly']);
        $this->terms(['billing' => 'monthly'], $this->other);
        $this->deliveredBy($rider, $this->book());
        $this->deliveredBy($rider, $this->book(['customer_id' => $this->other->id]));
        $invoice = ShipperInvoices::create($this->shipper, BatchExpiry::today(), null);
        $herInvoice = ShipperInvoices::create($this->other, BatchExpiry::today(), null);
        $this->get(route('shipper.invoices', $this->code))->assertOk()->assertSee($invoice->invoiceNumber())->assertSee('to pay')->assertDontSee($herInvoice->invoiceNumber());
        $this->get(route('shipper.invoice', [$this->code, $invoice->id]))->assertOk();
        $this->get(route('shipper.invoice', [$this->code, $herInvoice->id]))->assertNotFound();
    }

    public function test_its_history_names_no_rider_staff_or_branch(): void
    {
        $rider = $this->rider('Secret Rider Name');
        $parcel = $this->book();
        \App\Actions\RunSheets::dispatch($rider, [$parcel->id], null);
        \App\Actions\ParcelDeliveries::fail($parcel->fresh(), 'not_home', null, null);
        $this->signIn();
        $this->get(route('shipper.parcel', [$this->code, $parcel->tracking_number]))->assertOk()->assertDontSee('Secret Rider Name')->assertSee(\App\Enums\DeliveryFailure::from('not_home')->label());
    }

    public function test_wrong_tries_are_stopped_and_a_login_turned_off_is_out_at_once(): void
    {
        $this->signIn();
        $this->login->update(['is_active' => false]);
        // Each real request reads the login again; the test's guard keeps the one it has.
        Auth::guard('shipper')->forgetUser();
        $this->get(route('shipper.parcels', $this->code))->assertRedirect(route('shipper.login', $this->code));

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('shipper.sign-in', $this->code), ['login' => '03001112222', 'password' => 'wrong'])->assertSessionHasErrors(['login' => 'That login or password isn\'t right.']);
        }

        $this->login->update(['is_active' => true]);
        $this->post(route('shipper.sign-in', $this->code), ['login' => '03001112222', 'password' => 'ali-parcels'])->assertSessionHasErrors('login');
        $this->assertFalse(Auth::guard('shipper')->check());
    }

    public function test_changing_the_password_ends_other_sessions(): void
    {
        $this->signIn();
        $this->post(route('shipper.password', $this->code), ['current' => 'nope', 'password' => 'new-parcels', 'password_confirmation' => 'new-parcels'])->assertSessionHasErrors('current');
        $this->post(route('shipper.password', $this->code), ['current' => 'ali-parcels', 'password' => 'new-parcels', 'password_confirmation' => 'new-parcels'])->assertSessionHasNoErrors();
        $this->get(route('shipper.parcels', $this->code))->assertOk();

        // The office sets another: this session was opened with the old one.
        ShipperAccess::saveLogin($this->shipper, ['name' => 'Ali', 'login' => '03001112222', 'password' => 'from-office'], $this->login->fresh());
        Auth::forgetGuards();
        $this->get(route('shipper.parcels', $this->code))->assertRedirect(route('shipper.login', $this->code));
    }

    public function test_it_belongs_to_one_courier_and_closes_with_it(): void
    {
        $this->signIn();
        $second = Shop::create(['name' => 'City Riders', 'business_category' => 'courier_network']);
        $code = ShipperAccess::portalCode($second);
        $this->assertNotSame($this->code, $code);
        // Another courier's address: not signed in there, and still signed in here.
        $this->get(route('shipper.parcels', $code))->assertRedirect(route('shipper.login', $code));
        $this->post(route('shipper.sign-in', $code), ['login' => '03001112222', 'password' => 'ali-parcels'])->assertSessionHasErrors('login');
        $this->get(route('shipper.parcels', $this->code))->assertOk();
        // Staff of another shop on the same browser change nothing.
        $this->actingAs(\App\Models\User::factory()->create(['shop_id' => $second->id, 'is_owner' => true]));
        $this->get(route('shipper.parcels', $this->code))->assertOk()->assertSee('Ali Traders');

        $this->get(route('shipper.login', 'nobody-here'))->assertNotFound();
        $this->shop->forceFill(['business_category' => 'local_courier'])->save();
        $this->get(route('shipper.parcels', $this->code))->assertNotFound();
        $this->shop->forceFill(['business_category' => 'courier_network', 'deactivated_at' => now()])->save();
        $this->assertSame(ShopStatus::Inactive, $this->shop->fresh()->status());
        $this->get(route('shipper.login', $this->code))->assertNotFound();
    }

    public function test_it_makes_and_turns_off_its_own_keys(): void
    {
        $this->signIn();
        $this->get(route('shipper.account', $this->code))->assertOk()->assertSee('Book from your own system');
        $this->post(route('shipper.token.create', $this->code), ['tokenName' => 'My website'])->assertSessionHas('token');
        $plain = session('token');
        $token = ShipperApiToken::sole();
        $this->assertSame([$this->shipper->id, ShipperApiToken::hash($plain)], [$token->customer_id, $token->token_hash]);
        $this->assertNotNull(ShipperAccess::byToken($plain));

        $foreign = ShipperApiToken::hash(ShipperAccess::createToken($this->other, 'Hers'));
        $this->post(route('shipper.token.revoke', [$this->code, ShipperApiToken::where('token_hash', $foreign)->sole()->id]))->assertNotFound();
        $this->post(route('shipper.token.revoke', [$this->code, $token->id]))->assertSessionHas('done');
        $this->assertNull(ShipperAccess::byToken($plain));
    }

    public function test_staff_give_access_from_the_shippers_page(): void
    {
        $this->get(route('customers.show', $this->shipper))->assertOk()->assertSee('data-shipper-access', false)->assertSee('/ship/city-riders');
        $page = Volt::test('customers.shipper-access', ['customerId' => $this->other->id])
            ->call('editLogin')->set('name', 'Sana')->set('login', '03001112222')->set('password', 'short')->call('saveLogin')->assertHasErrors(['login', 'password'])
            ->set('login', 'Sana@Example.com')->set('password', 'sana-parcels')->call('saveLogin')->assertHasNoErrors()->assertSee('sana@example.com');
        $page->set('tokenName', 'Shop')->call('createToken')->assertSee(ShipperAccess::TOKEN_PREFIX)->call('revokeToken', ShipperApiToken::sole()->id)->assertDontSee('data-new-key', false);

        // Without Courier Setup it can be seen and not changed; a local courier has none of it.
        $this->actingAs($this->branchStaff($this->lahore, ['customers', 'parcels']));
        Volt::test('customers.shipper-access', ['customerId' => $this->other->id])->assertDontSee('Add Login')->call('editLogin')->assertForbidden();
        $this->shop->update(['business_category' => 'local_courier']);
        $this->actingAs($this->owner->fresh())->get(route('customers.show', $this->shipper))->assertOk()->assertDontSee('data-shipper-access', false);
    }
}
