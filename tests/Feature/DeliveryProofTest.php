<?php

namespace Tests\Feature;

use App\Actions\DeliveryProofs;
use App\Actions\LoadSheets;
use App\Actions\SalesOrders;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalesOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\DistributionFixtures;
use Tests\TestCase;

/**
 * Proof of delivery: on the salesman's phone (My Route › Deliveries) a photo
 * or the customer's signature is required; in the office it is optional.
 * Files sit on the private disk under the shop's own folder.
 */
class DeliveryProofTest extends TestCase
{
    use DistributionFixtures, RefreshDatabase;

    protected User $salesman;

    protected Customer $buyer;

    protected SalesOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(DeliveryProofs::DISK);
        Carbon::setTestNow('2026-11-20 08:00:00');
        $this->useShop('distributor');
        $this->stock(100);

        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Salesman', 'permissions' => ['sales']]);
        $this->salesman = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]);
        $this->buyer = $this->customer(['name' => 'Bilal', 'business_name' => 'Bilal Store', 'address' => 'Shop 4, Shah Alam Market']);
        $this->order = $this->book();
    }

    protected function book(): SalesOrder
    {
        $order = SalesOrders::save(null, $this->buyer->id, [['product_id' => $this->tea->id, 'quantity' => 10, 'unit_price' => 1400]], null, null, null, $this->owner->id);
        LoadSheets::create([$order->id], '2026-11-20', 'LES-1234', null, $this->salesman->id, null, null, $this->owner->id);

        return $order->fresh();
    }

    protected function signature(): string
    {
        $image = imagecreatetruecolor(40, 20);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    protected function deliver(array $fields = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->salesman)
            ->postJson(route('my-route.deliver', $this->order), $fields + ['paid_from' => 'cash']);
    }

    public function test_the_phone_needs_a_photo_or_a_signature(): void
    {
        $this->deliver(['received_by' => 'Bilal'])->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->assertSame(SalesOrderStatus::Booked, $this->order->fresh()->status);

        $this->deliver(['signature' => 'data:image/png;base64,'.base64_encode('not a png')])
            ->assertUnprocessable()->assertJsonValidationErrors('signature');
        $this->assertSame([], Storage::disk(DeliveryProofs::DISK)->allFiles());
    }

    public function test_a_photo_delivers_the_order_and_is_kept_in_the_shops_folder(): void
    {
        $line = $this->order->lines->sole();

        $this->deliver([
            'photo' => UploadedFile::fake()->image('goods.jpg', 800, 600),
            'received_by' => 'Bilal\'s son',
            'collected' => '5000',
            'delivered' => [$line->id => '8'],
        ])->assertOk()->assertJson(['message' => 'Delivered.']);

        $order = $this->order->fresh();
        $this->assertSame(SalesOrderStatus::Delivered, $order->status);
        $this->assertSame('Bilal\'s son', $order->received_by);
        $this->assertStringStartsWith(DeliveryProofs::folder($this->shop->id).'/', $order->proof_photo_path);
        Storage::disk(DeliveryProofs::DISK)->assertExists($order->proof_photo_path);
        $this->assertNull($order->proof_signature_path);

        $sale = Sale::sole();
        $this->assertSame(11200.0, (float) $sale->total, 'eight delivered of ten');
        $this->assertSame(6200.0, $sale->amountDue());

        // The page sends it again after a dropped connection: answered as done, nothing doubled.
        $this->deliver(['photo' => UploadedFile::fake()->image('goods.jpg')])->assertOk();
        $this->assertSame(1, Sale::count());
        $this->assertCount(1, Storage::disk(DeliveryProofs::DISK)->allFiles());
    }

    public function test_a_signature_is_enough_and_only_the_vans_salesman_or_owner_can_deliver(): void
    {
        $role = Role::where('name', 'Salesman')->sole();
        $stranger = User::factory()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id, 'is_owner' => false]);
        $this->deliver(['signature' => $this->signature()], $stranger)->assertNotFound();

        $this->deliver(['signature' => $this->signature()])->assertOk();

        $order = $this->order->fresh();
        Storage::disk(DeliveryProofs::DISK)->assertExists($order->proof_signature_path);
        $this->assertNull($order->proof_photo_path);
    }

    public function test_the_proof_opens_only_for_this_shops_users(): void
    {
        $this->deliver(['photo' => UploadedFile::fake()->image('goods.jpg'), 'signature' => $this->signature()])->assertOk();
        $order = $this->order->fresh();

        $this->actingAs($this->owner)->get(route('sales-orders.show', $order))->assertOk()->assertSeeHtml('data-delivery-proof');
        $this->actingAs($this->owner)->get(route('sales-orders.proof', [$order, 'photo']))->assertOk()->assertHeader('Cache-Control');
        $this->actingAs($this->owner)->get(route('sales-orders.proof', [$order, 'signature']))->assertOk();

        $this->useShop('distributor');
        $this->actingAs($this->owner)->get(route('sales-orders.proof', [$order, 'photo']))->assertNotFound();
    }

    public function test_the_office_may_record_a_delivery_with_or_without_proof(): void
    {
        Livewire::actingAs($this->owner)->test('sales-orders.show', ['order' => $this->order])
            ->call('openDeliver')
            ->set('receivedBy', 'Bilal')
            ->set('signature', $this->signature())
            ->call('deliver')
            ->assertHasNoErrors();

        $order = $this->order->fresh();
        $this->assertSame(SalesOrderStatus::Delivered, $order->status);
        $this->assertSame('Bilal', $order->received_by);
        Storage::disk(DeliveryProofs::DISK)->assertExists($order->proof_signature_path);

        $second = $this->book();
        Livewire::actingAs($this->owner)->test('sales-orders.show', ['order' => $second])
            ->call('openDeliver')
            ->call('deliver')
            ->assertHasNoErrors();
        $this->assertSame(SalesOrderStatus::Delivered, $second->fresh()->status);
        $this->assertNull($second->fresh()->proof_photo_path);
    }

    public function test_the_salesman_sees_their_vans_stops_and_brings_one_back(): void
    {
        $this->actingAs($this->salesman)->get(route('my-route.index'))->assertOk();

        Livewire::actingAs($this->salesman)->test('my-route.index')
            ->call('show', 'deliver')
            ->assertSee('Bilal Store')
            ->assertSee('Shah Alam Market')
            ->assertSeeHtml('data-route-stop="'.$this->order->id.'"')
            ->call('bringBack', $this->order->id)
            ->assertDontSeeHtml('data-route-stop="'.$this->order->id.'"');

        $this->assertNull($this->order->fresh()->load_sheet_id);
        $this->assertSame(SalesOrderStatus::Booked, $this->order->fresh()->status);
    }
}
