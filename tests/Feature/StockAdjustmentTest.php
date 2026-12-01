<?php

namespace Tests\Feature;

use App\Actions\CreateStockIn;
use App\Actions\StockAdjustments;
use App\Enums\StockMovementKind;
use App\Enums\WriteOffReason;
use App\Models\Product;
use App\Models\Role;
use App\Models\Shop;
use App\Models\StockIn;
use App\Models\StockInPayment;
use App\Models\StockMovement;
use App\Models\StockWriteOff;
use App\Models\User;
use App\ReportQueries\PurchaseReport;
use App\ReportQueries\StockMovementHealth;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Adjust stock (stock-adjust permission), which replaced the free stock box
 * on the Products form: less is a write-off, more is an adjustment batch at a
 * cost; both logged as Stock adjustment. The form sets stock only when a
 * product is created.
 */
class StockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    protected Shop $shop;

    protected User $owner;

    protected Product $soap;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 08:00:00');

        $this->shop = Shop::create(['name' => 'Karim Store', 'business_category' => 'kiryana']);
        $this->owner = User::factory()->create(['shop_id' => $this->shop->id, 'is_owner' => true]);
        $this->actingAs($this->owner);
        $this->soap = Product::create(['shop_id' => $this->shop->id, 'type' => 'accessory', 'name' => 'Soap', 'price' => 120, 'cost_price' => 70, 'stock_quantity' => 0, 'details' => ['category' => null]]);
        CreateStockIn::handle([['product_id' => $this->soap->id, 'quantity' => 10, 'cost_price' => 80, 'selling_price' => 120]], null, 'paid', null, '2026-11-01', null, $this->owner->id);
    }

    protected function staff(array $permissions): User
    {
        $role = Role::create(['shop_id' => $this->shop->id, 'name' => 'Staff '.count($permissions), 'permissions' => $permissions]);

        return User::factory()->staff()->create(['shop_id' => $this->shop->id, 'role_id' => $role->id]);
    }

    public function test_less_stock_is_a_write_off_logged_as_an_adjustment(): void
    {
        $writeOff = StockAdjustments::adjust($this->soap, -3, WriteOffReason::Lost, 'shelf count', null, $this->owner->id);

        $this->assertInstanceOf(StockWriteOff::class, $writeOff);
        $this->assertSame(WriteOffReason::Lost, $writeOff->reason);
        $this->assertSame(7, $this->soap->fresh()->stock_quantity);
        $row = StockMovement::where('kind', StockMovementKind::Adjustment->value)->sole();
        $this->assertSame([-3, 7, $writeOff->id, '80.00'], [$row->quantity, $row->balance_after, $row->source_id, $row->cost_price]);
        $this->assertTrue((new StockMovementHealth($this->shop->id))->isHealthy());
    }

    public function test_more_stock_is_an_adjustment_batch_at_the_newest_cost_with_nothing_owed_or_paid(): void
    {
        $this->assertSame(80.0, StockAdjustments::defaultCost($this->soap));

        $batch = StockAdjustments::adjust($this->soap, 4, WriteOffReason::CountCorrection, 'found in the back', 80, $this->owner->id);

        $this->assertInstanceOf(StockIn::class, $batch);
        $this->assertSame([4, '80.00', '320.00', WriteOffReason::CountCorrection->value, null], [$batch->quantity, $batch->cost_price, $batch->total_cost, $batch->adjustment_reason, $batch->vendor_id]);
        $this->assertSame(0.0, $batch->amountOwed());
        $this->assertSame(0, StockInPayment::where('stock_in_id', $batch->id)->count());   // no money moved
        $this->assertSame(14, $this->soap->fresh()->stock_quantity);
        $this->assertSame(0.0, (new PurchaseReport('2026-11-20', '2026-11-20'))->totals()['purchases']);   // not a purchase

        $row = StockMovement::where('kind', StockMovementKind::Adjustment->value)->sole();
        $this->assertSame([4, 14, $batch->id], [$row->quantity, $row->balance_after, $row->stock_in_id]);
    }

    public function test_the_ledger_posts_found_stock_against_adjustments_not_a_vendor(): void
    {
        $batch = StockAdjustments::adjust($this->soap, 4, WriteOffReason::CountCorrection, null, 80, $this->owner->id);

        $lines = collect((new \App\Ledger\Builders\StockInBuilder)->lines($batch))->map(fn ($line) => [(string) $line->account, $line->paise])->all();
        $this->assertEqualsCanonicalizing([[(string) \App\Ledger\ChartOfAccounts::INVENTORY, 32000], [(string) \App\Ledger\ChartOfAccounts::ADJUSTMENTS, -32000]], $lines);
    }

    public function test_bad_adjustments_are_refused_and_change_nothing(): void
    {
        foreach ([
            fn () => StockAdjustments::adjust($this->soap, 2, WriteOffReason::Damaged, null, 80, $this->owner->id),   // damage can't add stock
            fn () => StockAdjustments::adjust($this->soap, 2, WriteOffReason::CountCorrection, null, null, $this->owner->id),   // no cost
            fn () => StockAdjustments::adjust($this->soap, -2, WriteOffReason::Other, '', null, $this->owner->id),   // Other needs a note
            fn () => StockAdjustments::adjust($this->soap, -20, WriteOffReason::Lost, null, null, $this->owner->id),   // more than there is
            fn () => StockAdjustments::adjust($this->soap, 1.5, WriteOffReason::CountCorrection, null, 80, $this->owner->id),   // half a piece
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('An adjustment that should be refused went through.');
            } catch (ValidationException) {
            }
        }

        $this->assertSame(10, $this->soap->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::where('kind', StockMovementKind::Adjustment->value)->count());
    }

    public function test_the_product_page_adjusts_by_count_or_change(): void
    {
        $this->get(route('products.show', $this->soap))->assertOk()->assertSee('data-adjust-stock', false);

        Livewire::test('products.adjust-stock', ['productId' => $this->soap->id])
            ->call('open')
            ->set('count', '6')->set('reason', WriteOffReason::Damaged->value)
            ->assertSee('-4')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(6, $this->soap->fresh()->stock_quantity);

        Livewire::test('products.adjust-stock', ['productId' => $this->soap->id])
            ->call('open')
            ->set('mode', 'change')->set('change', '2')
            ->assertSet('cost', '80.00')
            ->call('save')->assertHasNoErrors();
        $this->assertSame(8, $this->soap->fresh()->stock_quantity);

        Livewire::test('products.adjust-stock', ['productId' => $this->soap->id])
            ->call('open')->set('mode', 'change')->set('change', '-50')->call('save')->assertHasErrors('change');
    }

    public function test_it_needs_the_stock_adjust_permission_which_products_alone_does_not_give(): void
    {
        $catalog = $this->staff(['products']);
        $this->actingAs($catalog)->get(route('products.show', $this->soap))->assertOk()->assertDontSee('data-adjust-stock', false);
        Livewire::actingAs($catalog)->test('products.adjust-stock', ['productId' => $this->soap->id])->call('open')->assertForbidden();

        $counter = $this->staff(['products', 'stock-adjust']);
        $this->actingAs($counter)->get(route('products.show', $this->soap))->assertSee('data-adjust-stock', false);
        Livewire::actingAs($counter)->test('products.adjust-stock', ['productId' => $this->soap->id])
            ->call('open')->set('count', '9')->call('save')->assertHasNoErrors();
        $this->assertSame(9, $this->soap->fresh()->stock_quantity);
    }

    public function test_the_products_form_sets_stock_only_on_create(): void
    {
        // Adding a product: its opening stock is typed here.
        Livewire::test('products.index')->call('openCreate')->assertSeeHtml('wire:model="stock_quantity"');

        // Editing shows the count and the way to change it, not a box to type over it.
        $form = Livewire::withQueryParams(['edit' => $this->soap->id])->test('products.index');
        $form->assertSee('data-stock-readonly', false)->assertSee('Adjust stock')->assertDontSeeHtml('wire:model="stock_quantity"');

        // A stock figure forced into the form is ignored; the rest saves as before.
        $form->set('stock_quantity', '99')->set('name', 'Soap Bar')->set('category', \App\Models\AccessoryCategoryOption::query()->value('name'))->call('save')->assertHasNoErrors();
        $this->assertSame(10, $this->soap->fresh()->stock_quantity);
        $this->assertSame('Soap Bar', $this->soap->fresh()->name);
    }
}
