<?php

use App\Actions\MenuItems;
use App\Actions\ModifierGroups;
use App\Livewire\Concerns\Toasts;
use App\Models\KitchenStation;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\ModifierGroup;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The menu (Food group P1): items with price, category, kitchen station,
 * add-on groups, deal parts and recipe; the add-on groups themselves; and
 * the categories. "Finished" switches an item off for today. The allergen
 * note is the shop's own text and is labelled as such everywhere.
 */
new #[Layout('layouts.app')] #[Title('Menu')] class extends Component
{
    use Toasts;

    #[Url(as: 'tab', except: 'items')]
    public string $tab = 'items';

    // Item form.
    public ?int $itemId = null;
    public string $name = '';
    public string $price = '';
    public string $categoryId = '';
    public string $stationId = '';
    public string $allergenNote = '';
    public bool $isDeal = false;
    /** @var list<string> */
    public array $groupIds = [];
    /** @var list<array{menu_item_id: string, quantity: string}> */
    public array $dealItems = [];
    /** @var list<array{product_id: string, quantity: string}> */
    public array $recipe = [];

    // Add-on group form.
    public ?int $groupId = null;
    public string $groupName = '';
    public string $groupMin = '0';
    public string $groupMax = '1';
    /** @var list<array{id: string, name: string, price: string}> */
    public array $groupOptions = [];

    // Category form.
    public ?int $categoryEditId = null;
    public string $categoryName = '';
    public string $categoryStationId = '';

    public function editItem(?int $id = null): void
    {
        $item = $id ? MenuItem::with(['modifierGroups', 'dealItems', 'recipeLines'])->findOrFail($id) : null;
        $this->itemId = $item?->id;
        $this->name = (string) $item?->name;
        $this->price = $item ? (string) (0 + $item->price) : '';
        $this->categoryId = (string) ($item?->menu_category_id ?? '');
        $this->stationId = (string) ($item?->kitchen_station_id ?? '');
        $this->allergenNote = (string) $item?->allergen_note;
        $this->isDeal = (bool) $item?->is_deal;
        $this->groupIds = $item ? $item->modifierGroups->pluck('id')->map(fn ($id) => (string) $id)->all() : [];
        $this->dealItems = $item ? $item->dealItems->map(fn ($part) => ['menu_item_id' => (string) $part->menu_item_id, 'quantity' => (string) $part->quantity])->all() : [];
        $this->recipe = $item ? $item->recipeLines->map(fn ($line) => ['product_id' => (string) $line->product_id, 'quantity' => \App\Support\Quantity::plain($line->quantity)])->all() : [];
        $this->recipe[] = ['product_id' => '', 'quantity' => ''];
        $this->dealItems[] = ['menu_item_id' => '', 'quantity' => '1'];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'menu-item');
    }

    public function addRecipeRow(): void
    {
        $this->recipe[] = ['product_id' => '', 'quantity' => ''];
    }

    public function addDealRow(): void
    {
        $this->dealItems[] = ['menu_item_id' => '', 'quantity' => '1'];
    }

    public function saveItem(): void
    {
        try {
            MenuItems::save(Auth::user()->shop_id, [
                'name' => $this->name, 'price' => $this->price, 'menu_category_id' => $this->categoryId, 'kitchen_station_id' => $this->stationId,
                'allergen_note' => $this->allergenNote, 'is_deal' => $this->isDeal, 'modifier_group_ids' => $this->groupIds,
                'deal_items' => $this->dealItems, 'recipe' => $this->recipe,
            ], $this->itemId ? MenuItem::findOrFail($this->itemId) : null);
        } catch (ValidationException $e) {
            $map = ['menuCategoryId' => 'categoryId', 'kitchenStationId' => 'stationId'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$map[$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'menu-item');
        $this->toastSuccess('Menu item saved.');
    }

    public function toggleAvailable(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        MenuItems::setAvailable($item, ! $item->is_available);
    }

    /** On the shop's own website or hidden from it (Settings › Online Store). */
    public function toggleWebsite(int $id): void
    {
        $item = MenuItem::findOrFail($id);
        MenuItems::setOnWebsite($item, (bool) $item->hidden_from_website);
    }

    public function removeItem(int $id): void
    {
        MenuItems::remove(MenuItem::findOrFail($id));
        $this->toastSuccess('Taken off the menu.');
    }

    public function editGroup(?int $id = null): void
    {
        $group = $id ? ModifierGroup::with('options')->findOrFail($id) : null;
        $this->groupId = $group?->id;
        $this->groupName = (string) $group?->name;
        $this->groupMin = (string) ($group?->min_choices ?? 0);
        $this->groupMax = (string) ($group?->max_choices ?? 1);
        $this->groupOptions = $group ? $group->options->map(fn ($o) => ['id' => (string) $o->id, 'name' => $o->name, 'price' => (string) (0 + $o->price)])->all() : [];
        $this->groupOptions[] = ['id' => '', 'name' => '', 'price' => '0'];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'modifier-group');
    }

    public function addOptionRow(): void
    {
        $this->groupOptions[] = ['id' => '', 'name' => '', 'price' => '0'];
    }

    public function saveGroup(): void
    {
        try {
            ModifierGroups::save(Auth::user()->shop_id, $this->groupName, (int) $this->groupMin, (int) $this->groupMax, $this->groupOptions, $this->groupId ? ModifierGroup::findOrFail($this->groupId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'modifier-group');
        $this->toastSuccess('Add-on group saved.');
    }

    public function removeGroup(int $id): void
    {
        ModifierGroups::remove(ModifierGroup::with('options')->findOrFail($id));
        $this->toastSuccess('Add-on group removed.');
    }

    public function editCategory(?int $id = null): void
    {
        $category = $id ? MenuCategory::findOrFail($id) : null;
        $this->categoryEditId = $category?->id;
        $this->categoryName = (string) $category?->name;
        $this->categoryStationId = (string) ($category?->kitchen_station_id ?? '');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'menu-category');
    }

    public function saveCategory(): void
    {
        try {
            MenuItems::saveCategory(Auth::user()->shop_id, $this->categoryName, $this->categoryStationId, $this->categoryEditId ? MenuCategory::findOrFail($this->categoryEditId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'menu-category');
        $this->toastSuccess('Category saved.');
    }

    public function with(): array
    {
        return [
            'items' => MenuItem::query()->with(['category', 'recipeLines'])->where('is_active', true)->orderBy('menu_category_id')->orderBy('sort_order')->orderBy('name')->get(),
            'categories' => MenuCategory::query()->with('station')->withCount('items')->orderBy('sort_order')->orderBy('name')->get(),
            'groups' => ModifierGroup::query()->with('options')->orderBy('name')->get(),
            'stations' => KitchenStation::query()->orderBy('sort_order')->orderBy('name')->get(),
            'ingredients' => Product::query()->orderBy('name')->get(['id', 'name', 'unit']),
            // The website column only for a shop with the online store (W3: every item is on it until hidden).
            'onlineStore' => (bool) Auth::user()->shop?->online_store_enabled,
            'dealParts' => MenuItem::query()->where('is_active', true)->where('is_deal', false)->when($this->itemId, fn ($q) => $q->whereKeyNot($this->itemId))->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Items, sizes and add-ons, deals, and what each one takes from stock">Menu</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="tab" wire:model.live="tab" :options="['items' => 'Items', 'addons' => 'Add-ons', 'categories' => 'Categories']" label="Menu section" class="max-w-md" />
        @if ($tab === 'items')
            <x-ui.button wire:click="editItem" data-add-item>Add Item</x-ui.button>
        @elseif ($tab === 'addons')
            <x-ui.button wire:click="editGroup" data-add-group>Add Add-on Group</x-ui.button>
        @else
            <x-ui.button wire:click="editCategory" data-add-category>Add Category</x-ui.button>
        @endif
    </div>

    @if ($tab === 'items')
        @if ($items->isEmpty())
            <x-ui.empty-state title="Your menu is empty" description="Add what you sell, with its price. A recipe (what one takes from stock) is optional but gives you food cost." />
        @else
            <x-ui.table :headers="$onlineStore ? ['Item', 'Category', 'Price', 'Recipe', 'Today', 'On website', ''] : ['Item', 'Category', 'Price', 'Recipe', 'Today', '']" data-menu-items>
                @foreach ($items as $item)
                    <tr wire:key="item-{{ $item->id }}">
                        <td class="px-4 py-2.5 text-sm"><span class="font-semibold text-ink">{{ $item->name }}</span>{{ $item->is_deal ? ' · deal' : '' }}
                            @if ($item->allergen_note)
                                <span class="block text-xs text-ink-faint">Your allergen note: {{ $item->allergen_note }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $item->category?->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format((float) $item->price, 0) }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $item->recipeLines->count() ? $item->recipeLines->count().' '.str('ingredient')->plural($item->recipeLines->count()) : ($item->is_deal ? 'From its parts' : 'None') }}</td>
                        <td class="px-4 py-2.5 text-sm"><button type="button" wire:click="toggleAvailable({{ $item->id }})" data-available="{{ $item->id }}">
                            <x-ui.badge :variant="$item->is_available ? 'success' : 'warning'">{{ $item->is_available ? 'Available' : 'Finished' }}</x-ui.badge></button></td>
                        @if ($onlineStore)
                            <td class="px-4 py-2.5 text-sm"><button type="button" wire:click="toggleWebsite({{ $item->id }})" data-website="{{ $item->id }}">
                                <x-ui.badge :variant="$item->hidden_from_website ? 'neutral' : 'success'">{{ $item->hidden_from_website ? 'Hidden' : 'Shown' }}</x-ui.badge></button></td>
                        @endif
                        <td class="px-4 py-2.5 text-right text-sm">
                            <x-ui.button size="sm" variant="ghost" wire:click="editItem({{ $item->id }})">Edit</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="removeItem({{ $item->id }})" confirm="Take {{ $item->name }} off the menu?">Remove</x-ui.button>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @elseif ($tab === 'addons')
        @if ($groups->isEmpty())
            <x-ui.empty-state title="No add-ons yet" description="Make groups like Size (pick 1) or Extras (up to 3), then tick them on the items they apply to." />
        @else
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($groups as $group)
                    <x-ui.card wire:key="group-{{ $group->id }}">
                        <div class="flex items-start justify-between">
                            <div>
                                <p class="font-semibold text-ink">{{ $group->name }}</p>
                                <p class="text-xs text-ink-faint">{{ $group->min_choices > 0 ? 'Required' : 'Optional' }} · up to {{ $group->max_choices }}</p>
                            </div>
                            <span><x-ui.button size="sm" variant="ghost" wire:click="editGroup({{ $group->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="removeGroup({{ $group->id }})" confirm="Remove {{ $group->name }}?">Remove</x-ui.button></span>
                        </div>
                        <p class="mt-2 text-sm text-ink-muted">{{ $group->options->map(fn ($o) => $o->name.((float) $o->price > 0 ? ' +'.number_format((float) $o->price, 0) : ''))->implode(', ') }}</p>
                    </x-ui.card>
                @endforeach
            </div>
        @endif
    @else
        @if ($categories->isEmpty())
            <x-ui.empty-state title="No categories" description="Burgers, BBQ, Drinks: each can send its items to a kitchen station." />
        @else
            <x-ui.table :headers="['Category', 'Kitchen station', 'Items', '']">
                @foreach ($categories as $cat)
                    <tr wire:key="category-{{ $cat->id }}">
                        <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $cat->name }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $cat->station?->name ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $cat->items_count }}</td>
                        <td class="px-4 py-2.5 text-right text-sm"><x-ui.button size="sm" variant="ghost" wire:click="editCategory({{ $cat->id }})">Edit</x-ui.button></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @endif

    <x-ui.modal name="menu-item" max-width="2xl">
        <form wire:submit="saveItem" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $itemId ? 'Edit item' : 'Add an item' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Name" name="name" for="itemName"><x-ui.input wire:model="name" id="itemName" placeholder="Zinger burger" /></x-ui.field>
                <x-ui.field label="Price (Rs)" name="price" for="itemPrice"><x-ui.input wire:model="price" id="itemPrice" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Category" name="categoryId" for="itemCategory">
                    <select wire:model="categoryId" id="itemCategory" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">None</option>
                        @foreach ($categories as $cat)
                            <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Kitchen station" name="stationId" for="itemStation" help="Blank: the category's station.">
                    <select wire:model="stationId" id="itemStation" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">From the category</option>
                        @foreach ($stations as $station)
                            <option value="{{ $station->id }}">{{ $station->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
            <x-ui.field label="Allergen note (optional)" name="allergenNote" for="itemAllergen" help="Your own words, shown as your note. Nobody checks or certifies it.">
                <x-ui.input wire:model="allergenNote" id="itemAllergen" placeholder="Contains nuts and dairy" />
            </x-ui.field>
            @if ($groups->isNotEmpty())
                <fieldset>
                    <legend class="text-sm font-semibold text-ink">Add-ons offered</legend>
                    <div class="mt-1 flex flex-wrap gap-3">
                        @foreach ($groups as $group)
                            <x-ui.checkbox wire:model="groupIds" value="{{ $group->id }}" :label="$group->name" />
                        @endforeach
                    </div>
                </fieldset>
            @endif
            <x-ui.checkbox wire:model.live="isDeal" value="1" label="This is a deal made of other items" />
            @if ($isDeal)
                <div class="space-y-2" data-deal-parts>
                    @foreach ($dealItems as $i => $part)
                        <div class="grid grid-cols-4 gap-2" wire:key="deal-{{ $i }}">
                            <select wire:model="dealItems.{{ $i }}.menu_item_id" class="col-span-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Deal item">
                                <option value="">Choose an item…</option>
                                @foreach ($dealParts as $option)
                                    <option value="{{ $option->id }}">{{ $option->name }}</option>
                                @endforeach
                            </select>
                            <x-ui.input wire:model="dealItems.{{ $i }}.quantity" type="number" min="1" max="99" aria-label="How many" />
                        </div>
                    @endforeach
                    <x-ui.error :messages="$errors->get('dealItems')" />
                    <x-ui.button size="sm" variant="ghost" wire:click="addDealRow">Add another part</x-ui.button>
                </div>
            @endif
            <div class="space-y-2" data-recipe>
                <p class="text-sm font-semibold text-ink">Recipe: what one takes from stock <span class="font-normal text-ink-faint">(optional{{ $isDeal ? '; the parts bring their own' : '' }})</span></p>
                @foreach ($recipe as $i => $row)
                    <div class="grid grid-cols-4 gap-2" wire:key="recipe-{{ $i }}">
                        <select wire:model="recipe.{{ $i }}.product_id" class="col-span-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" aria-label="Ingredient">
                            <option value="">Choose an ingredient…</option>
                            @foreach ($ingredients as $product)
                                <option value="{{ $product->id }}">{{ $product->name }} ({{ $product->unit->symbol() ?: 'pcs' }})</option>
                            @endforeach
                        </select>
                        <x-ui.input wire:model="recipe.{{ $i }}.quantity" type="number" min="0" step="0.001" aria-label="Quantity" placeholder="0.15" />
                        <x-ui.error class="col-span-4" :messages="array_merge($errors->get('recipe.'.$i.'.product_id'), $errors->get('recipe.'.$i.'.quantity'))" />
                    </div>
                @endforeach
                <x-ui.button size="sm" variant="ghost" wire:click="addRecipeRow">Add an ingredient</x-ui.button>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'menu-item' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="modifier-group" max-width="lg">
        <form wire:submit="saveGroup" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $groupId ? 'Edit add-on group' : 'Add an add-on group' }}</h2>
            <div class="grid grid-cols-3 gap-3">
                <x-ui.field label="Name" name="groupName" for="groupName" class="col-span-3"><x-ui.input wire:model="groupName" id="groupName" placeholder="Size" /></x-ui.field>
                <x-ui.field label="Must pick at least" name="groupMin" for="groupMin"><x-ui.input wire:model="groupMin" id="groupMin" type="number" min="0" max="20" /></x-ui.field>
                <x-ui.field label="Can pick up to" name="groupMax" for="groupMax"><x-ui.input wire:model="groupMax" id="groupMax" type="number" min="1" max="20" /></x-ui.field>
            </div>
            <div class="space-y-2">
                @foreach ($groupOptions as $i => $option)
                    <div class="grid grid-cols-3 gap-2" wire:key="opt-{{ $i }}">
                        <x-ui.input wire:model="groupOptions.{{ $i }}.name" class="col-span-2" aria-label="Choice" placeholder="Large" />
                        <x-ui.input wire:model="groupOptions.{{ $i }}.price" type="number" min="0" step="1" aria-label="Adds (Rs)" />
                    </div>
                @endforeach
                <x-ui.error :messages="$errors->get('groupOptions')" />
                <x-ui.button size="sm" variant="ghost" wire:click="addOptionRow">Add a choice</x-ui.button>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'modifier-group' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="menu-category" max-width="md">
        <form wire:submit="saveCategory" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $categoryEditId ? 'Edit category' : 'Add a category' }}</h2>
            <x-ui.field label="Name" name="categoryName" for="categoryName"><x-ui.input wire:model="categoryName" id="categoryName" placeholder="Burgers" /></x-ui.field>
            <x-ui.field label="Kitchen station" name="categoryStationId" for="categoryStation">
                <select wire:model="categoryStationId" id="categoryStation" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">None</option>
                    @foreach ($stations as $station)
                        <option value="{{ $station->id }}">{{ $station->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'menu-category' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
