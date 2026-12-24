<?php

namespace Tests\Feature;

use App\Actions\OrderConfirmations;
use App\Actions\StoreConnections;
use App\Enums\ChannelProvider;
use App\Enums\ConnectionStatus;
use App\Enums\NotificationType;
use App\Enums\OnlineTool;
use App\Enums\OrderConfirmationStatus;
use App\Enums\StoreOrderStatus;
use App\Models\CustomerNotification;
use App\Models\OrderConfirmation;
use App\Models\Shop;
use App\Models\ShopChannelConnection;
use App\Models\StoreOrder;
use App\Models\StoreOrderItem;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\OnlineShopFixtures;
use Tests\TestCase;

/**
 * Asking the buyer of an online-store order or a social sale to confirm it
 * before it ships: a Confirm / Cancel page, sent by WhatsApp when that's
 * connected and from the shop's own WhatsApp otherwise. The answer is only
 * recorded; the order is left for the shop to decide.
 */
class OrderConfirmationTest extends TestCase
{
    use OnlineShopFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openOnlineShop();
    }

    protected function storeOrder(array $attributes = []): StoreOrder
    {
        $this->shop->update(['online_store_enabled' => true]);
        $connection = StoreConnections::create($this->shop->id, 'stylehub.pk', null)['connection'];
        $order = StoreOrder::create([
            'shop_id' => $this->shop->id, 'store_connection_id' => $connection->id, 'external_order_id' => '1001', 'event_id' => 'e1',
            'customer_name' => 'Sana', 'customer_phone' => '0322 1112223', 'delivery_address' => 'Gulberg', 'payment_method' => StoreOrder::COD,
            'shipping_amount' => 200, 'placed_at' => now(),
        ] + $attributes);
        StoreOrderItem::create(['shop_id' => $this->shop->id, 'store_order_id' => $order->id, 'product_id' => $this->suit->id, 'product_name' => 'Lawn Suit', 'quantity' => 2, 'unit_price' => 3500]);

        return $order;
    }

    public function test_every_online_type_has_the_tool_and_other_trades_dont(): void
    {
        foreach (['social_seller', 'daraz_seller', 'online_brand'] as $category) {
            $this->assertTrue(Shop::create(['name' => $category, 'business_category' => $category])->usesTool(OnlineTool::OrderConfirmations), $category);
        }

        $this->assertFalse(Shop::create(['name' => 'Corner', 'business_category' => 'clothing'])->usesTool(OnlineTool::OrderConfirmations));
    }

    public function test_without_whatsapp_messaging_the_shop_gets_a_link_to_send_itself(): void
    {
        $order = $this->storeOrder();

        Livewire::test('online-orders.confirmation', ['storeOrderId' => $order->id])
            ->assertSee('Ask to confirm')
            ->call('ask')
            ->assertHasNoErrors()
            ->assertSee('Send on WhatsApp')
            ->assertSee('Waiting for the buyer');

        $confirmation = OrderConfirmation::sole();
        $this->assertSame([$order->id, null, '923221112223', OrderConfirmationStatus::Asked, false],
            [$confirmation->store_order_id, $confirmation->sale_id, $confirmation->phone, $confirmation->status, $confirmation->sent_by_whatsapp]);

        $url = OrderConfirmations::shareUrl($confirmation, $order);
        $this->assertStringStartsWith('https://wa.me/923221112223?text=', $url);
        $text = rawurldecode(substr($url, strpos($url, '=') + 1));
        // Goods plus delivery, and the page's own link.
        $this->assertStringContainsString('Assalam o Alaikum Sana!', $text);
        $this->assertStringContainsString('Rs 7,200', $text);
        $this->assertStringContainsString($confirmation->url(), $text);
        $this->assertSame(0, CustomerNotification::count());

        // The order page carries the panel.
        $this->get(route('online-orders.show', $order))->assertOk()->assertSee('Buyer confirmation');
    }

    public function test_the_buyer_confirms_once_on_the_page_and_the_shop_sees_it(): void
    {
        $order = $this->storeOrder();
        $confirmation = OrderConfirmations::ask($order, $this->owner->id, app(CustomerNotifications::class))['confirmation'];
        auth()->logout();

        $this->get($confirmation->url())->assertOk()->assertSee('Your order '.$order->orderNumber())->assertSee('Lawn Suit')
            ->assertSee('Rs 7,200.00')->assertSee('Yes, confirm my order');
        $this->post(route('order-confirmation.store', $confirmation->token), ['answer' => 'confirm'])->assertRedirect($confirmation->url());
        $this->get($confirmation->url())->assertSee('You confirmed this order')->assertDontSee('Yes, confirm my order');

        // A second answer is refused: a change of mind goes through the shop.
        $this->post(route('order-confirmation.store', $confirmation->token), ['answer' => 'cancel'])->assertSessionHasErrors('answer');
        $this->assertSame(OrderConfirmationStatus::Confirmed, $confirmation->fresh()->status);
        $this->assertNotNull($confirmation->fresh()->answered_at);

        // The order itself is untouched.
        $this->assertSame(StoreOrderStatus::Pending, $order->fresh()->status);

        $this->actingAs($this->owner);
        Livewire::test('online-orders.confirmation', ['storeOrderId' => $order->id])->assertSee('Buyer confirmed');
    }

    public function test_a_cancel_is_recorded_and_asking_again_reopens_the_same_link(): void
    {
        $order = $this->storeOrder();
        $notifications = app(CustomerNotifications::class);
        $confirmation = OrderConfirmations::ask($order, $this->owner->id, $notifications)['confirmation'];
        OrderConfirmations::answer($confirmation, false);
        $this->assertSame(OrderConfirmationStatus::Cancelled, $confirmation->fresh()->status);

        $again = OrderConfirmations::ask($order, $this->owner->id, $notifications)['confirmation'];
        $this->assertSame([$confirmation->id, $confirmation->token, OrderConfirmationStatus::Asked], [$again->id, $again->token, $again->status]);
        $this->assertNull($again->answered_at);
        $this->assertSame(1, OrderConfirmation::count());
    }

    public function test_a_rejected_order_cant_be_asked_or_answered(): void
    {
        $order = $this->storeOrder();
        $confirmation = OrderConfirmations::ask($order, $this->owner->id, app(CustomerNotifications::class))['confirmation'];
        $order->update(['status' => StoreOrderStatus::Rejected]);

        try {
            OrderConfirmations::ask($order->fresh(), $this->owner->id, app(CustomerNotifications::class));
            $this->fail('A rejected order should not be asked about.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('confirmation', $e->errors());
        }

        auth()->logout();
        $this->get($confirmation->url())->assertOk()->assertSee('This order is closed')->assertDontSee('Yes, confirm my order');
        $this->post(route('order-confirmation.store', $confirmation->token), ['answer' => 'confirm'])->assertSessionHasErrors('answer');
        $this->get(route('order-confirmation.show', str_repeat('a', 40)))->assertNotFound();
        $this->get(route('order-confirmation.show', 'short'))->assertNotFound();
    }

    public function test_a_social_sale_is_asked_from_its_sale_page(): void
    {
        $sale = $this->codSale();

        $this->get(route('sales.show', $sale))->assertOk()->assertSee('Buyer confirmation');
        Livewire::test('online-orders.confirmation', ['saleId' => $sale->id])->call('ask')->assertHasNoErrors()->assertSee('Send on WhatsApp');

        $confirmation = OrderConfirmation::sole();
        $this->assertSame([null, $sale->id, '923214445556'], [$confirmation->store_order_id, $confirmation->sale_id, $confirmation->phone]);

        auth()->logout();
        $this->get($confirmation->url())->assertOk()->assertSee('Your order '.$sale->invoiceNumber())->assertSee('Rs 3,750.00');
    }

    public function test_a_sale_made_from_a_store_order_is_asked_about_on_that_order(): void
    {
        $sale = $this->codSale();
        $order = $this->storeOrder(['status' => StoreOrderStatus::Accepted, 'sale_id' => $sale->id]);

        Livewire::test('online-orders.confirmation', ['saleId' => $sale->id])->call('ask')->assertHasNoErrors();

        $this->assertSame([$order->id, null], [OrderConfirmation::sole()->store_order_id, OrderConfirmation::sole()->sale_id]);
    }

    public function test_with_whatsapp_messaging_the_link_goes_out_as_the_order_update_template(): void
    {
        $this->shop->update(['whatsapp_messaging_enabled' => true]);
        ShopChannelConnection::create(['shop_id' => $this->shop->id, 'provider' => ChannelProvider::WhatsApp, 'external_id' => '100200300', 'waba_id' => '900',
            'display_name' => 'Style Hub', 'access_token' => 'token', 'status' => ConnectionStatus::Connected, 'connected_at' => now()]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out']]], 200)]);
        $order = $this->storeOrder();

        $result = OrderConfirmations::ask($order, $this->owner->id, app(CustomerNotifications::class));

        $notification = CustomerNotification::sole();
        $this->assertSame([NotificationType::OrderConfirmation, 'order_update', OrderConfirmation::class],
            [$notification->type, $notification->template_key, $notification->notifiable_type]);
        $this->assertStringContainsString($result['confirmation']->url(), $notification->body);
        // Marked sent only when WhatsApp took it; otherwise the shop is told why and sends the link itself.
        $this->assertSame($result['sent'], $result['confirmation']->fresh()->sent_by_whatsapp);
        $this->assertSame($result['sent'], $result['error'] === null);
    }

    public function test_a_shop_without_the_tool_sees_no_panel_and_cant_ask(): void
    {
        $this->shop->update(['business_category' => 'clothing']);
        $this->owner->refresh();
        $sale = $this->codSale();

        Livewire::test('online-orders.confirmation', ['saleId' => $sale->id])->assertDontSee('Buyer confirmation')->call('ask')->assertStatus(404);
        $this->assertSame(0, OrderConfirmation::count());
    }
}
