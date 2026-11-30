<?php

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Enums\RecipeOwner;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\RecipeLine;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Production (Food group P1, bakery): what is made in-house. Each finished
 * product has a recipe for one unit; recording "made 40" takes those
 * ingredients from stock (any shortfall goes on the food-cost report, never
 * blocks) and adds 40 to stock as a batch of its own, costed from what the
 * ingredients cost, with its own expiry date.
 */
new #[Layout('layouts.app')] #[Title('Production')] class extends Component
{
    use Toasts;

    public string $productId = '';
    public string $quantity = '';
    public string $madeOn = '';
    public string $expiryDate = '';
    public string $note = '';

    public ?int $recipeFor = null;
    /** @var list<array{product_id: string, quantity: string}> */
    public array $recipe = [];

    public function mount(): void
    {
        $this->madeOn = BatchExpiry::today();
    }

    public function record(): void
    {
        try {
            $run = ProductionRuns::record(Auth::user()->shop_id, (int) $this->productId, $this->quantity, $this->madeOn, $this->expiryDate ?: null, $this->note, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset('quantity', 'expiryDate', 'note');
        $this->toastSuccess('Recorded. Cost Rs '.number_format((float) $run->total_cost, 2).((float) $run->shortfall_cost > 0 ? '; some ingredients weren\'t in stock (see Food Reports)' : '').'.');
    }

    public function cancelRun(int $id): void
    {
        try {
            ProductionRuns::cancel(ProductionRun::findOrFail($id), 'Entered by mistake', Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Undone. The ingredients are back in stock.');
    }

    public function editRecipe(int $productId): void
    {
        $this->recipeFor = Product::findOrFail($productId)->id;
        $this->recipe = RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->where('recipeable_id', $productId)->orderBy('id')->get()
            ->map(fn ($line) => ['product_id' => (string) $line->product_id, 'quantity' => \App\Support\Quantity::plain($line->quantity)])->all();
        $this->recipe[] = ['product_id' => '', 'quantity' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'product-recipe');
    }

    public function addRecipeRow(): void
    {
        $this->recipe[] = ['product_id' => '', 'quantity' => ''];
    }

    public function saveRecipe(): void
    {
        try {
            Recipes::save(Auth::user()->shop_id, RecipeOwner::Product, (int) $this->recipeFor, $this->recipe);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'product-recipe');
        $this->toastSuccess('Recipe saved.');
    }

    public function with(): array
    {
        $withRecipe = RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->distinct()->pluck('recipeable_id')->map(fn ($id) => (int) $id)->all();

        return [
            'products' => Product::query()->orderBy('name')->get(['id', 'name', 'unit']),
            'withRecipe' => $withRecipe,
            'runs' => ProductionRun::query()->with(['product', 'batch'])->latest('made_on')->latest('id')->limit(50)->get(),
            'recipeProduct' => $this->recipeFor ? Product::find($this->recipeFor) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="What you make in-house, from its recipe, into stock with its own expiry">Production</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card>
            <form wire:submit="record" class="space-y-3" data-production-form>
                <h2 class="text-base font-bold text-ink">Record what was made</h2>
                <x-ui.field label="Product" name="productId" for="productionProduct">
                    <select wire:model="productId" id="productionProduct" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($products->filter(fn ($p) => in_array($p->id, $withRecipe, true)) as $product)
                            <option value="{{ $product->id }}">{{ $product->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="How many" name="quantity" for="productionQuantity"><x-ui.input wire:model="quantity" id="productionQuantity" type="number" min="0" step="0.001" /></x-ui.field>
                    <x-ui.field label="Made on" name="madeOn" for="productionMadeOn"><x-ui.input wire:model="madeOn" id="productionMadeOn" type="date" /></x-ui.field>
                </div>
                <x-ui.field label="Expires on" name="expiryDate" for="productionExpiry" help="Sold soonest-expiry first; can't be sold after it."><x-ui.input wire:model="expiryDate" id="productionExpiry" type="date" /></x-ui.field>
                <x-ui.field label="Note" name="note" for="productionNote" help="Optional"><x-ui.input wire:model="note" id="productionNote" /></x-ui.field>
                <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
            </form>
        </x-ui.card>

        <div class="space-y-4 lg:col-span-2">
            <x-ui.card :padding="false">
                <div class="flex items-center justify-between px-5 py-3"><h2 class="text-base font-bold text-ink">Recipes</h2></div>
                <ul class="divide-y divide-line text-sm" data-recipes>
                    @foreach ($products as $product)
                        <li wire:key="recipe-{{ $product->id }}" class="flex items-center justify-between px-5 py-2">
                            <span class="text-ink">{{ $product->name }}</span>
                            <x-ui.button size="sm" variant="ghost" wire:click="editRecipe({{ $product->id }})">{{ in_array($product->id, $withRecipe, true) ? 'Edit recipe' : 'Add recipe' }}</x-ui.button>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>

            @if ($runs->isNotEmpty())
                <x-ui.table :headers="['Made', 'Product', 'Quantity', 'Cost', 'Expires', '']" data-runs>
                    @foreach ($runs as $run)
                        <tr wire:key="run-{{ $run->id }}">
                            <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $run->made_on->format('d M') }}</td>
                            <td class="px-4 py-2.5 text-sm {{ $run->isCancelled() ? 'text-ink-faint line-through' : 'text-ink' }}">{{ $run->product?->name }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink">{{ \App\Support\Quantity::plain($run->quantity) }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format((float) $run->total_cost, 2) }}{{ (float) $run->shortfall_cost > 0 ? ' (+ Rs '.number_format((float) $run->shortfall_cost, 2).' not in stock)' : '' }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $run->expiry_date?->format('d M Y') ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-right text-sm">
                                @unless ($run->isCancelled())
                                    <x-ui.button size="sm" variant="ghost" wire:click="cancelRun({{ $run->id }})" confirm="Undo this production entry? Its ingredients go back to stock.">Undo</x-ui.button>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>
    </div>

    <x-ui.modal name="product-recipe" max-width="lg">
        <form wire:submit="saveRecipe" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Recipe for one {{ $recipeProduct?->name }}</h2>
            @foreach ($recipe as $i => $row)
                <div class="grid grid-cols-4 gap-2" wire:key="prow-{{ $i }}">
                    <select wire:model="recipe.{{ $i }}.product_id" class="col-span-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Ingredient">
                        <option value="">Choose an ingredient…</option>
                        @foreach ($products->reject(fn ($p) => $p->id === $recipeFor) as $product)
                            <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->unit->symbol() ?: 'pcs' }})</option>
                        @endforeach
                    </select>
                    <x-ui.input wire:model="recipe.{{ $i }}.quantity" type="number" min="0" step="0.001" aria-label="Quantity" />
                    <x-ui.error class="col-span-4" :messages="array_merge($errors->get('recipe.'.$i.'.product_id'), $errors->get('recipe.'.$i.'.quantity'))" />
                </div>
            @endforeach
            <x-ui.button size="sm" variant="ghost" wire:click="addRecipeRow">Add an ingredient</x-ui.button>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'product-recipe' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
