<?php

namespace Tests\Feature;

use App\Actions\DarazImports;
use App\Actions\StoreConnections;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\CourierKey;
use App\Enums\Integration;
use App\Enums\MarketplaceImportKind;
use App\Enums\StoreDriver;
use App\Enums\WhatsAppOrderStatus;
use App\Models\CourierConnection;
use App\Models\MarketplaceImport;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopChannelConnection;
use App\Models\StoreConnection;
use App\Models\User;
use App\Models\WhatsAppContact;
use App\Models\WhatsAppOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Screens that wait on an outside service show what they're for and where to
 * connect it, over a blurred preview of themselves, until it's connected
 * (x-ui.connect-first, App\Enums\Integration).
 */
class ConnectFirstTest extends TestCase
{
    use RefreshDatabase;

    protected function owner(Shop $shop): User
    {
        $owner = User::factory()->create(['shop_id' => $shop->id, 'is_owner' => true]);
        $this->actingAs($owner);

        return $owner;
    }

    protected function whatsapp(Shop $shop, ConnectionStatus $status = ConnectionStatus::Connected): ShopChannelConnection
    {
        return ShopChannelConnection::create([
            'shop_id' => $shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100'.$shop->id, 'waba_id' => '900',
            'access_token' => 'token', 'status' => $status, 'connected_at' => now(),
        ]);
    }

    public function test_whatsapp_orders_shows_the_connect_card_over_a_blurred_preview_until_whatsapp_is_connected(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'whatsapp_ordering_enabled' => true]);
        $this->owner($shop);

        $this->get(route('whatsapp-orders.index'))->assertOk()
            ->assertSee('data-connect-first="whatsapp"', false)
            ->assertSee('data-connect-preview', false)
            ->assertSee('aria-hidden="true" inert', false)
            ->assertSee('Take orders on WhatsApp')
            ->assertSee('Connect WhatsApp')
            ->assertSee(e(Integration::WhatsApp->connectUrl()), false)
            ->assertDontSee('No orders waiting for review');

        $this->whatsapp($shop);

        $this->get(route('whatsapp-orders.index'))->assertOk()
            ->assertDontSee('data-connect-first', false)
            ->assertSee('No orders waiting for review');
    }

    public function test_an_expired_connection_with_orders_keeps_the_orders_under_a_reconnect_notice(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'whatsapp_ordering_enabled' => true]);
        $this->owner($shop);
        $connection = $this->whatsapp($shop, ConnectionStatus::Expired);
        $contact = WhatsAppContact::create(['shop_id' => $shop->id, 'shop_channel_connection_id' => $connection->id, 'wa_id' => '923001234567', 'profile_name' => 'Ayesha']);
        $order = WhatsAppOrder::create(['shop_id' => $shop->id, 'whatsapp_contact_id' => $contact->id, 'status' => WhatsAppOrderStatus::Pending, 'submitted_at' => now(), 'delivery_address' => 'Lahore']);

        $this->get(route('whatsapp-orders.index'))->assertOk()
            ->assertDontSee('data-connect-first=', false)
            ->assertSee('data-connect-notice="whatsapp"', false)
            ->assertSee('Reconnect')
            ->assertSee($order->orderNumber());
    }

    public function test_someone_who_cannot_open_integrations_is_told_who_can_instead_of_getting_a_dead_button(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'whatsapp_ordering_enabled' => true]);
        $role = Role::create(['shop_id' => $shop->id, 'name' => 'Cashier', 'permissions' => ['whatsapp-orders']]);
        $this->actingAs(User::factory()->staff()->create(['shop_id' => $shop->id, 'role_id' => $role->id]));

        $this->get(route('whatsapp-orders.index'))->assertOk()
            ->assertSee('data-connect-first="whatsapp"', false)
            ->assertSee('data-connect-ask', false)
            ->assertSee('Ask the shop owner')
            ->assertDontSee('data-connect-action', false);
    }

    public function test_online_store_orders_counts_only_a_connection_that_feeds_it(): void
    {
        $shop = Shop::create(['name' => 'Style Hub', 'online_store_enabled' => true]);
        $this->owner($shop);
        $overlay = fn () => $this->get(route('online-orders.index'))->assertOk();

        $overlay()->assertSee('data-connect-first="online-store"', false)->assertSee('Connect your store')
            ->assertSee(e(route('settings.index', ['tab' => 'integrations', 'section' => 'online-store'])), false);

        // A Daraz import, a delivery app's kitchen connection and a Shopify store that never finished connecting don't feed it.
        $base = ['shop_id' => $shop->id, 'signing_secret' => 'secret'];
        StoreConnection::create($base + ['public_id' => 'chn_daraz', 'driver' => StoreDriver::Daraz, 'name' => 'Daraz']);
        StoreConnection::create($base + ['public_id' => 'chn_kitchen', 'driver' => StoreDriver::Api, 'name' => 'Delivery app', 'to_kitchen' => true]);
        StoreConnection::create($base + ['public_id' => 'chn_shopify', 'driver' => StoreDriver::Shopify, 'name' => 'Shopify']);
        $this->assertFalse(Integration::OnlineStore->isConnected($shop));
        $overlay()->assertSee('data-connect-first="online-store"', false);

        StoreConnections::create($shop->id, 'stylehub.pk', null);
        $this->assertTrue(Integration::OnlineStore->isConnected($shop));
        $overlay()->assertDontSee('data-connect-first', false)->assertSee('No orders waiting for review');
    }

    public function test_shipments_waits_for_a_courier_account_unless_the_shop_types_parcels_in_by_hand(): void
    {
        $shop = Shop::create(['name' => 'Style Hub', 'couriers_enabled' => true, 'business_category' => 'clothing']);
        $this->owner($shop);

        $this->get(route('shipments.index'))->assertOk()
            ->assertSee('data-connect-first="couriers"', false)
            ->assertSee('Book parcels with your courier')
            ->assertSee(e(Integration::Couriers->connectUrl()), false)
            ->assertDontSee('No parcels here');

        $courier = CourierConnection::create(['shop_id' => $shop->id, 'courier' => CourierKey::Leopards, 'credentials' => ['api_key' => 'k'], 'status' => ConnectionStatus::Connected]);
        $this->get(route('shipments.index'))->assertOk()->assertDontSee('data-connect-first', false)->assertSee('No parcels here');

        $courier->update(['status' => ConnectionStatus::Error]);
        $this->get(route('shipments.index'))->assertOk()->assertSee('data-connect-first="couriers"', false);

        // An online seller records parcels by hand from the sale, so its list never waits on a courier.
        $seller = Shop::create(['name' => 'Insta Seller', 'business_category' => 'social_seller']);
        $this->owner($seller);
        $this->get(route('shipments.index'))->assertOk()->assertDontSee('data-connect-first', false)->assertSee('No parcels here');
    }

    public function test_customer_messages_replaces_the_plain_warning_with_the_connect_card(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'whatsapp_messaging_enabled' => true]);
        $this->owner($shop);

        $this->get(route('whatsapp-messages.index'))->assertOk()
            ->assertSee('data-connect-first="whatsapp"', false)
            ->assertSee('Message customers on WhatsApp')
            ->assertDontSee('WhatsApp is not connected yet');

        $this->whatsapp($shop);
        $this->get(route('whatsapp-messages.index'))->assertOk()->assertDontSee('data-connect-first', false)->assertSee('Payment reminders');
    }

    public function test_meta_ads_waits_for_the_ad_account_but_keeps_the_marketing_tabs(): void
    {
        $shop = Shop::create(['name' => 'Ali Mobiles', 'whatsapp_ordering_enabled' => true, 'social_enabled' => true, 'ads_enabled' => true]);
        $this->owner($shop);

        $this->get(route('marketing.ads'))->assertOk()
            ->assertSee('data-connect-first="ads"', false)
            ->assertSee('Connect ad account')
            ->assertSee(e(route('settings.index', ['tab' => 'integrations', 'section' => 'ads'])), false)
            ->assertSee(route('marketing.posts'))
            ->assertDontSee('Connect your Meta ad account in Settings');

        ShopChannelConnection::create(['shop_id' => $shop->id, 'provider' => ChannelProvider::MetaAds, 'external_id' => 'act_1', 'access_token' => 't', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        $this->get(route('marketing.ads'))->assertOk()->assertDontSee('data-connect-first', false)->assertSee('Start a new ad');
    }

    public function test_every_connect_button_lands_on_its_own_integrations_sub_tab(): void
    {
        $shop = Shop::create(['name' => 'All In', 'business_category' => 'online_brand', 'whatsapp_ordering_enabled' => true, 'social_enabled' => true, 'ads_enabled' => true, 'online_store_enabled' => true, 'couriers_enabled' => true]);
        $owner = $this->owner($shop);

        $opens = [
            'whatsapp' => 'WhatsApp Business number so customers can browse and order',
            'online-store' => 'Connect your own online store.',
            'couriers' => 'Book parcels with your own courier accounts.',
            'ads' => 'Needed to run paid ads.',
            'daraz' => 'Bring in your Daraz orders and payouts from the files Seller Center gives you.',
        ];

        foreach (Integration::cases() as $integration) {
            $this->assertTrue($integration->connectableBy($owner), $integration->name);
            $page = $this->get($integration->connectUrl())->assertOk()->assertSee($opens[$integration->value]);

            foreach (array_diff_key($opens, [$integration->value => true]) as $other) {
                $page->assertDontSee($other);
            }
        }
    }

    public function test_daraz_is_out_of_the_menu_until_its_owner_connects_it(): void
    {
        foreach (['social_seller', 'daraz_seller', 'online_brand'] as $type) {
            $shop = Shop::create(['name' => $type, 'business_category' => $type]);
            $this->owner($shop);
            $link = 'href="'.route('daraz.index').'"';

            $this->get(route('dashboard'))->assertOk()->assertDontSee($link, false);
            $this->get(route('daraz.index'))->assertOk()->assertSee('data-connect-first="daraz"', false)->assertSee(Integration::Daraz->connectUrl());
            // Opening the page connects nothing.
            $this->assertNull(DarazImports::existing($shop));

            Livewire::test('settings.daraz')->call('connect')->assertRedirect(route('daraz.index'));
            $connection = DarazImports::existing($shop);
            $this->get(route('dashboard'))->assertSee($link, false);
            $this->get(route('daraz.index'))->assertOk()->assertDontSee('data-connect-first', false);

            Livewire::test('settings.daraz')->assertSee('Connected')->call('disconnect');
            $this->get(route('dashboard'))->assertDontSee($link, false);

            // The same row comes back, so a file imported before is still recognised.
            $this->assertSame($connection->id, DarazImports::connect($shop)->id);
        }
    }

    public function test_daraz_files_are_refused_until_it_is_connected(): void
    {
        $shop = Shop::create(['name' => 'Not Yet', 'business_category' => 'daraz_seller']);
        $this->owner($shop);

        $this->expectException(ValidationException::class);
        DarazImports::connection($shop);
    }

    public function test_a_shop_already_using_daraz_keeps_it(): void
    {
        $shop = Shop::create(['name' => 'Used It', 'business_category' => 'daraz_seller']);
        $opened = Shop::create(['name' => 'Only Looked', 'business_category' => 'daraz_seller']);
        $this->owner($shop);

        foreach ([$shop, $opened] as $s) {
            DarazImports::connect($s);
            DarazImports::disconnect($s);
        }
        MarketplaceImport::create(['shop_id' => $shop->id, 'store_connection_id' => DarazImports::existing($shop)->id, 'kind' => MarketplaceImportKind::Orders, 'file_name' => 'orders.csv', 'summary' => []]);

        // Disconnected, it still reads what it has, with a note to connect again.
        $this->get(route('dashboard'))->assertSee('href="'.route('daraz.index').'"', false);
        $this->get(route('daraz.index'))->assertOk()->assertDontSee('data-connect-first', false)->assertSee(Integration::Daraz->connectUrl());

        // On deploy the shop that used it counts as connected; the one that only opened the page doesn't.
        (require database_path('migrations/2027_01_03_090100_connect_daraz_for_shops_already_using_it.php'))->up();
        $this->assertNotNull(DarazImports::existing($shop)->connected_at);
        $this->assertNull(DarazImports::existing($opened)->connected_at);
    }

    public function test_only_online_sellers_can_connect_daraz(): void
    {
        $owner = $this->owner(Shop::create(['name' => 'Kapra', 'business_category' => 'clothing']));

        $this->assertFalse(Integration::Daraz->connectableBy($owner));
        Livewire::test('settings.daraz')->assertForbidden();
    }
}
