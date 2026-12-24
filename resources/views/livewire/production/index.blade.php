<?php

use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Enums\CompanyTool;
use App\Enums\RecipeOwner;
use App\Livewire\Concerns\RecordsByproducts;
use App\Livewire\Concerns\RecordsFinalInspection;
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
 * Production (Food group P1, bakery; Company group P1, manufacturer): what
 * is made in-house. Each finished product has a recipe (a factory's bill of
 * materials) for one unit; recording "made 40" takes those ingredients from
 * stock and adds 40 to stock as a batch of its own, costed from what they
 * cost, with its own expiry date. A bakery is never stopped (any shortfall
 * goes on the food-cost report); a factory's run is refused when materials
 * are short, adds labour and overhead per unit, and records its rejects
 * (App\Actions\ProductionRuns).
 */
new #[Layout('layouts.app')] #[Title('Production')] class extends Component
{
    use RecordsByproducts, RecordsFinalInspection, Toasts;

    public string $productId = '';
    public string $quantity = '';
    public string $madeOn = '';
    public string $expiryDate = '';
    public string $note = '';
    public string $rejectedQuantity = '';
    /** Why they were rejected (App\Enums\RejectReason), for all of them; a work order's completion can split them. */
    public string $rejectReason = '';

    /** A factory (CompanyTool::Manufacturing): materials, not ingredients; rejects and labour & overhead. */
    public bool $manufacturing = false;

    public ?int $recipeFor = null;
    public string $conversionCost = '';
    /** @var list<array{product_id: string, quantity: string}> */
    public array $recipe = [];

    public function mount(): void
    {
        $this->madeOn = BatchExpiry::today();
        $this->manufacturing = Auth::user()->shop->usesTool(CompanyTool::Manufacturing);
    }

    public function record(): void
    {
        $this->resetErrorBag();

        try {
            $rejects = $this->manufacturing && $this->rejectReason !== '' ? [['reason' => $this->rejectReason, 'quantity' => $this->rejectedQuantity]] : [];
            $run = $this->withFinalInspection(fn () => ProductionRuns::record(
                Auth::user()->shop_id, (int) $this->productId, $this->quantity, $this->madeOn, $this->expiryDate ?: null, $this->note, Auth::id(),
                $this->manufacturing ? $this->rejectedQuantity : 0, $rejects, $this->manufacturing ? $this->byproducts : [],
            ));
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset('quantity', 'expiryDate', 'note', 'rejectedQuantity', 'rejectReason', 'byproducts');
        $this->toastSuccess('Recorded. Cost Rs '.number_format($run->mainCost(), 2).((float) $run->shortfall_cost > 0 ? '; some ingredients weren\'t in stock (see Food Reports)' : '').'.');
    }

    public function cancelRun(int $id): void
    {
        try {
            ProductionRuns::cancel(ProductionRun::findOrFail($id), 'Entered by mistake', Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($this->manufacturing ? 'Undone. The materials are back in stock.' : 'Undone. The ingredients are back in stock.');
    }

    public function editRecipe(int $productId): void
    {
        $product = Product::findOrFail($productId);
        $this->recipeFor = $product->id;
        $this->conversionCost = (float) $product->conversion_cost > 0 ? (string) (0 + $product->conversion_cost) : '';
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
            \Illuminate\Support\Facades\DB::transaction(function () {
                if ($this->manufacturing) {
                    ProductionRuns::setConversionCost(Product::findOrFail($this->recipeFor), $this->conversionCost);
                }

                Recipes::save(Auth::user()->shop_id, RecipeOwner::Product, (int) $this->recipeFor, $this->recipe);
            });
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'product-recipe');
        $this->toastSuccess($this->manufacturing ? 'Bill of materials saved.' : 'Recipe saved.');
    }

    public function with(): array
    {
        $withRecipe = RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->distinct()->pluck('recipeable_id')->map(fn ($id) => (int) $id)->all();

        return [
            'products' => Product::query()->orderBy('name')->get(['id', 'name', 'unit']),
            'withRecipe' => $withRecipe,
            'runs' => ProductionRun::query()->with(['product', 'batch', 'byproducts'])->latest('made_on')->latest('id')->limit(50)->get(),
            'byproductChoices' => $this->manufacturing && $this->byproducts !== [] ? $this->byproductChoices(is_numeric($this->productId) ? (int) $this->productId : null) : collect(),
            'recipeProduct' => $this->recipeFor ? Product::find($this->recipeFor) : null,
            'finalChecks' => $this->finalChecks(is_numeric($this->productId) ? (int) $this->productId : null),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$manufacturing ? 'What you make, from its bill of materials, into stock at its full cost' : 'What you make in-house, from its recipe, into stock with its own expiry'">Production</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card>
            <form wire:submit="record" class="space-y-3" data-production-form>
                <h2 class="text-base font-bold text-ink">Record what was made</h2>
                <x-ui.field label="Product" name="productId" for="productionProduct">
                    <select wire:model.live="productId" id="productionProduct" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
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
                @if ($manufacturing)
                    <div class="grid grid-cols-2 gap-3">
                        <x-ui.field label="Rejected" name="rejectedQuantity" for="productionRejected" help="Of those, how many failed checks. Only the good ones go into stock, at the cost of the whole run."><x-ui.input wire:model="rejectedQuantity" id="productionRejected" type="number" min="0" step="0.001" placeholder="0" /></x-ui.field>
                        <x-ui.field label="Why" name="rejects" for="productionRejectReason" help="Optional; shows on Production costs">
                            <select wire:model="rejectReason" id="productionRejectReason" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                <option value="">Not recorded</option>
                                @foreach (\App\Enums\RejectReason::cases() as $reason)
                                    <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                                @endforeach
                            </select>
                        </x-ui.field>
                    </div>
                @endif
                @if ($manufacturing)
                    @include('livewire.production.partials.byproducts')
                @endif
                @include('livewire.quality.partials.final-checks')
                <x-ui.field label="Expires on" name="expiryDate" for="productionExpiry" help="Sold soonest-expiry first; can't be sold after it."><x-ui.input wire:model="expiryDate" id="productionExpiry" type="date" /></x-ui.field>
                <x-ui.field label="Note" name="note" for="productionNote" help="Optional"><x-ui.input wire:model="note" id="productionNote" /></x-ui.field>
                <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
            </form>
        </x-ui.card>

        <div class="min-w-0 space-y-4 lg:col-span-2">
            <x-ui.card :padding="false">
                <div class="flex items-center justify-between px-5 py-3"><h2 class="text-base font-bold text-ink">{{ $manufacturing ? 'Bills of materials' : 'Recipes' }}</h2></div>
                <ul class="divide-y divide-line text-sm" data-recipes>
                    @foreach ($products as $product)
                        <li wire:key="recipe-{{ $product->id }}" class="flex items-center justify-between px-5 py-2">
                            <span class="text-ink">{{ $product->name }}</span>
                            <x-ui.button size="sm" variant="ghost" wire:click="editRecipe({{ $product->id }})">{{ in_array($product->id, $withRecipe, true) ? ($manufacturing ? 'Edit materials' : 'Edit recipe') : ($manufacturing ? 'Add materials' : 'Add recipe') }}</x-ui.button>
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
                            <td class="px-4 py-2.5 text-sm text-ink">{{ \App\Support\Quantity::plain($run->quantity) }}@if ((float) $run->rejected_quantity > 0)<span
                                class="block text-xs text-ink-faint">{{ \App\Support\Quantity::plain($run->rejected_quantity) }} rejected</span>@endif
                                @include('livewire.production.partials.byproduct-list')</td>
                            <td
                                class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($run->mainCost(), 2) }}{{ (float) $run->shortfall_cost > 0
                                    ? ' (+ Rs '.number_format((float) $run->shortfall_cost, 2).' not in stock)' : '' }}</td>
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
            <h2 class="text-lg font-bold text-ink">{{ $manufacturing ? 'Materials for one' : 'Recipe for one' }} {{ $recipeProduct?->name }}</h2>
            @foreach ($recipe as $i => $row)
                <div class="grid grid-cols-4 gap-2" wire:key="prow-{{ $i }}">
                    <select wire:model="recipe.{{ $i }}.product_id" class="col-span-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Ingredient">
                        <option value="">{{ $manufacturing ? 'Choose a material…' : 'Choose an ingredient…' }}</option>
                        @foreach ($products->reject(fn ($p) => $p->id === $recipeFor) as $product)
                            <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->unit->symbol() ?: 'pcs' }})</option>
                        @endforeach
                    </select>
                    <x-ui.input wire:model="recipe.{{ $i }}.quantity" type="number" min="0" step="0.001" aria-label="Quantity" />
                    <x-ui.error class="col-span-4" :messages="array_merge($errors->get('recipe.'.$i.'.product_id'), $errors->get('recipe.'.$i.'.quantity'))" />
                </div>
            @endforeach
            <x-ui.button size="sm" variant="ghost" wire:click="addRecipeRow">{{ $manufacturing ? 'Add a material' : 'Add an ingredient' }}</x-ui.button>
            @if ($manufacturing)
                <x-ui.field label="Labour & overhead per unit (Rs)" name="conversionCost" for="productionConversion" help="A fixed amount added to each unit's cost: wages, power, rent. Applies to runs from now on."><x-ui.input wire:model="conversionCost" id="productionConversion" type="number" min="0" step="0.01" placeholder="0" /></x-ui.field>
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'product-recipe' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
