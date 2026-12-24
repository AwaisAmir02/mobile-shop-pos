<?php

namespace Tests\Feature;

use App\Actions\CancelSale;
use App\Actions\Recipes;
use App\Enums\RecipeOwner;
use App\Enums\StockMovementKind;
use App\Models\FoodIngredientUse;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use Tests\Concerns\ServiceTradeFixtures;
use Tests\TestCase;

/** Stock a service uses up each time (hair colour, AC gas): taken when billed, costed on the line, given back on cancel. */
class ServiceProductsUsedTest extends TestCase
{
    use RefreshDatabase, ServiceTradeFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openServiceShop('salon');
    }

    public function test_billing_a_service_takes_its_products_and_costs_the_line(): void
    {
        Recipes::save($this->shop->id, RecipeOwner::ServiceItem, $this->facial->id, [['product_id' => $this->shampoo->id, 'quantity' => '0.5']]);

        $sale = $this->bill([$this->serviceLine($this->facial, null, ['quantity' => 2])]);

        $this->assertSame('9', rtrim(rtrim((string) $this->shampoo->fresh()->stock_quantity, '0'), '.'));
        $line = $sale->items()->where('service_item_id', $this->facial->id)->firstOrFail();
        $this->assertSame(700.0, round((float) $line->line_cost, 2));
        $this->assertSame(350.0, round((float) $line->cost_price, 2));
        $this->assertTrue(StockMovement::where('kind', StockMovementKind::ServiceUse->value)->where('product_id', $this->shampoo->id)->exists());
    }

    public function test_a_service_without_products_leaves_stock_alone(): void
    {
        $sale = $this->bill([$this->serviceLine($this->haircut)]);

        $this->assertSame(10, (int) $this->shampoo->fresh()->stock_quantity);
        $this->assertSame(0, FoodIngredientUse::where('sale_id', $sale->id)->count());
    }

    public function test_short_stock_never_blocks_the_bill_and_is_recorded(): void
    {
        Recipes::save($this->shop->id, RecipeOwner::ServiceItem, $this->facial->id, [['product_id' => $this->shampoo->id, 'quantity' => '12']]);

        $sale = $this->bill([$this->serviceLine($this->facial)]);

        $this->assertNotNull($sale->id);
        $this->assertSame(0, (int) $this->shampoo->fresh()->stock_quantity);
        $this->assertSame(2.0, round((float) FoodIngredientUse::where('sale_id', $sale->id)->where('shortfall', true)->sum('quantity'), 2));
    }

    public function test_cancelling_the_bill_gives_the_products_back(): void
    {
        Recipes::save($this->shop->id, RecipeOwner::ServiceItem, $this->facial->id, [['product_id' => $this->shampoo->id, 'quantity' => '1']]);
        $sale = $this->bill([$this->serviceLine($this->facial)]);
        $this->assertSame(9, (int) $this->shampoo->fresh()->stock_quantity);

        CancelSale::handle($sale, $this->owner->id, 'wrong client');

        $this->assertSame(10, (int) $this->shampoo->fresh()->stock_quantity);
        $this->assertTrue(StockMovement::where('kind', StockMovementKind::ServiceUseReturned->value)->exists());
    }

    public function test_the_service_form_saves_products_used_and_shows_the_count(): void
    {
        Volt::test('service-menu.index')
            ->call('openService', $this->facial->id)
            ->call('addProductUsed')
            ->set('productsUsed.0.product_id', (string) $this->shampoo->id)
            ->set('productsUsed.0.quantity', '0.25')
            ->call('saveService')->assertHasNoErrors();

        $this->assertSame(1, $this->facial->productsUsed()->count());
        $this->get(route('service-menu.index'))->assertOk()->assertSee('data-service-products', false);

        Volt::test('service-menu.index')->call('openService', $this->facial->id)
            ->assertSet('productsUsed.0.product_id', (string) $this->shampoo->id)
            ->set('productsUsed.0.product_id', '999999')
            ->call('saveService')->assertHasErrors('productsUsed.0.product_id');
    }
}
