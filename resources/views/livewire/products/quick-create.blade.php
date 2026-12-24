<?php

use App\Actions\CreateProduct;
use App\Enums\LimitKey;
use App\Enums\PtaStatus;
use App\Enums\QuantityUnit;
use App\Exceptions\UsageLimitReached;
use App\Livewire\Concerns\Toasts;
use App\Livewire\Concerns\UploadsImages;
use App\Models\AccessoryCategoryOption;
use App\Models\Brand;
use App\Models\MainCategory;
use App\Services\BarcodeService;
use App\Services\Billing\Entitlements;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Attributes\Reactive;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

new class extends Component
{
    use Toasts, UploadsImages, WithFileUploads;

    #[Reactive]
    public string $defaultMainCategorySlug = '';

    public string $type = '';
    public string $name = '';
    public $image = null;
    public string $price = '';
    public string $cost_price = '';
    public string $stock_quantity = '0';
    public string $unit = 'piece';
    public string $shelf_life_days = '';
    public string $barcode = '';

    public string $brand = '';
    public string $model = '';
    public string $imei = '';
    // Phones: PtaStatus value, blank for not recorded.
    public string $pta = '';

    public string $category = '';

    protected string $typeBeforeCreate = '';

    public function mount(): void
    {
        MainCategory::ensureDefaultsExist();
        $this->syncDefaultType();
    }

    public function updatedDefaultMainCategorySlug(): void
    {
        $this->syncDefaultType();
    }

    protected function syncDefaultType(): void
    {
        $this->type = $this->defaultMainCategorySlug !== ''
            ? $this->defaultMainCategorySlug
            : MainCategory::defaultSlug(Auth::user()->shop);
    }

    public function updatingType(string $value): void
    {
        if ($value === '__create__') {
            $this->typeBeforeCreate = $this->type;
        }
    }

    public function updatedType(): void
    {
        if ($this->type === '__create__') {
            $this->type = $this->typeBeforeCreate !== '' ? $this->typeBeforeCreate : MainCategory::defaultSlug(Auth::user()->shop);
            $this->dispatch('open-modal', name: 'quick-create-main-category');

            return;
        }

        $this->resetErrorBag();
        $this->category = '';
    }

    #[On('main-category-created')]
    public function onMainCategoryCreated(string $slug): void
    {
        $this->type = $slug;
        $this->category = '';
    }

    protected string $brandBeforeCreate = '';

    public function updatingBrand(string $value): void
    {
        if ($value === '__create__') {
            $this->brandBeforeCreate = $this->brand;
        }
    }

    public function updatedBrand(): void
    {
        if ($this->brand === '__create__') {
            $this->brand = $this->brandBeforeCreate;
            $this->dispatch('open-modal', name: 'quick-create-brand');
        }
    }

    #[On('brand-created')]
    public function onBrandCreated(string $name): void
    {
        $this->brand = $name;
    }

    public function updatedCategory(): void
    {
        if ($this->category === '__create__') {
            $this->category = '';
            $this->dispatch('open-modal', name: 'quick-create-accessory-category');
        }
    }

    #[On('accessory-category-created')]
    public function onAccessoryCategoryCreated(string $categoryName): void
    {
        $this->category = $categoryName;
    }

    protected function measuredEnabled(): bool
    {
        return (bool) Auth::user()->shop?->measured_units_enabled;
    }

    protected function formUnit(): QuantityUnit
    {
        return $this->measuredEnabled() && ! in_array($this->type, QuantityUnit::PIECE_ONLY_TYPES, true)
            ? QuantityUnit::fromValue($this->unit)
            : QuantityUnit::Piece;
    }

    public function with(): array
    {
        $mainCategories = MainCategory::query()->orderBy('name')->get();
        $currentMainCategory = $mainCategories->firstWhere('slug', $this->type);

        return [
            'mainCategories' => $mainCategories,
            'expiryEnabled' => (bool) Auth::user()->shop?->expiry_tracking_enabled,
            'formUnit' => $this->formUnit(),
            'showUnitField' => $this->measuredEnabled() && ! in_array($this->type, QuantityUnit::PIECE_ONLY_TYPES, true),
            'brands' => Brand::query()->orderBy('name')->get(),
            'accessoryCategoryOptions' => collect([
                ['value' => '__create__', 'label' => 'New Sub-Category', 'image' => null, 'special' => true, 'modal' => 'quick-create-accessory-category'],
            ])->concat(
                AccessoryCategoryOption::query()
                    ->when($currentMainCategory, fn ($query) => $query->where('main_category_id', $currentMainCategory->id))
                    ->orderBy('name')
                    ->get()
                    ->map(fn (AccessoryCategoryOption $option) => [
                        'value' => $option->name,
                        'label' => $option->name,
                        'image' => $option->imageUrl(),
                    ])
            )->all(),
        ];
    }

    public function save(): void
    {
        $this->barcode = trim($this->barcode);
        $this->validate([...CreateProduct::rules(Auth::user()->shop_id, $this->type, null, $this->formUnit()), 'shelf_life_days' => ['nullable', 'integer', 'min:1', 'max:3650']]);

        try {
            app(Entitlements::class)->ensureCanAdd(Auth::user()->shop, LimitKey::Products);
        } catch (UsageLimitReached $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $attributes = [
            'type' => $this->type,
            'name' => $this->name,
            'price' => $this->price,
            'cost_price' => $this->cost_price !== '' ? $this->cost_price : null,
            'stock_quantity' => $this->stock_quantity,
            'unit' => $this->formUnit(),
            'shelf_life_days' => Auth::user()->shop?->expiry_tracking_enabled && $this->shelf_life_days !== '' ? (int) $this->shelf_life_days : null,
            'details' => CreateProduct::detailsForType($this->type, $this->category, $this->brand, $this->model, $this->imei, PtaStatus::fromInput($this->pta)),
        ];

        if (Auth::user()->canUseBarcodes()) {
            $attributes['barcode'] = $this->barcode !== '' ? $this->barcode : null;
        }

        try {
            $product = CreateProduct::handle($attributes);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) {
                throw $e;
            }

            throw ValidationException::withMessages([
                'barcode' => BarcodeService::duplicateMessageFor(Auth::user()->shop_id, $this->barcode) ?? 'This barcode is already in use.',
            ]);
        }

        if ($this->image) {
            $product->image_path = $this->storeImage($this->image, 'products', $product->image_path);
            $product->save();
        }

        $this->toastSuccess('Product added.');
        $this->dispatch('close-modal', name: 'quick-create-product');
        $this->dispatch(
            'product-created',
            productId: $product->id,
            mainCategorySlug: $product->type,
            subCategoryName: $product->details['category'] ?? '',
        );
        $this->reset(['name', 'image', 'price', 'cost_price', 'brand', 'model', 'imei', 'pta', 'category', 'barcode', 'unit', 'shelf_life_days']);
        $this->stock_quantity = '0';
    }

    public function generateBarcode(): void
    {
        abort_unless(Auth::user()->canUseBarcodes(), 403);

        $this->barcode = BarcodeService::generateUniqueFor(Auth::user()->shop_id);
        $this->resetErrorBag('barcode');
    }

    public function close(): void
    {
        $this->dispatch('close-modal', name: 'quick-create-product');
        $this->reset(['name', 'image', 'price', 'cost_price', 'brand', 'model', 'imei', 'pta', 'category', 'barcode', 'unit', 'shelf_life_days']);
        $this->stock_quantity = '0';
        $this->syncDefaultType();
        $this->resetErrorBag();
    }
}; ?>

<div>
    <x-ui.modal name="quick-create-product" max-width="xl">
        <form wire:submit="save" class="p-6">
            <h2 class="text-lg font-semibold text-ink">New Product</h2>

            <div class="mt-5 space-y-5">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <x-ui.field label="Main Category" name="type" for="quickProductType">
                        <x-ui.select wire:model.live="type" id="quickProductType">
                            <option value="__create__">+ New Main Category</option>
                            @foreach ($mainCategories as $option)
                                <option value="{{ $option->slug }}">{{ $option->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>

                    <x-ui.field label="Product Name" name="name" for="quickProductName">
                        <x-ui.input wire:model="name" id="quickProductName" autofocus />
                    </x-ui.field>
                </div>

                <x-ui.field label="Image" name="image" for="quickProductImage" help="Optional">
                    <x-ui.file-input wire:model="image" id="quickProductImage" :preview="$this->previewUrl($image, null)" />
                </x-ui.field>

                @if ($type === 'mobile')
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-ui.field label="Brand" name="brand" for="quickProductBrand">
                            <x-ui.select wire:model.live="brand" id="quickProductBrand">
                                <option value="">Select a brand</option>
                                <option value="__create__">+ New Brand</option>
                                @foreach ($brands as $option)
                                    <option value="{{ $option->name }}">{{ $option->name }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>

                        <x-ui.field label="Model" name="model" for="quickProductModel" help="Optional">
                            <x-ui.input wire:model="model" id="quickProductModel" placeholder="e.g. Galaxy A15" />
                        </x-ui.field>
                    </div>
                @endif

                <div @class(['grid grid-cols-1 gap-4', 'sm:grid-cols-2' => $type === 'mobile'])>
                    @if ($type === 'mobile')
                        <x-ui.field label="IMEI" name="imei" for="quickProductImei" help="Optional. 15 digits: dial *#06# or check the box">
                            <x-ui.input wire:model="imei" id="quickProductImei" inputmode="numeric" maxlength="20" />
                        </x-ui.field>
                        <x-ui.field label="PTA status" name="pta" for="quickProductPta" help="Optional. Shown on the bill when sold">
                            <div wire:key="pta-{{ $pta }}">
                                <x-ui.select wire:model="pta" id="quickProductPta" data-quick-product-pta>
                                    <option value="">Not recorded</option>
                                    @foreach (PtaStatus::cases() as $status)
                                        <option value="{{ $status->value }}">{{ $status->label() }}</option>
                                    @endforeach
                                </x-ui.select>
                            </div>
                        </x-ui.field>
                    @endif

                    <x-ui.field label="Sub-Category" name="category" for="quickProductCategory" :help="$type === 'accessory' ? null : 'Optional'">
                        <x-ui.image-select
                            wire:key="quick-product-category-select-{{ $type }}"
                            wire-model="category"
                            :options="$accessoryCategoryOptions"
                            id="quickProductCategory"
                            placeholder="Select a sub-category"
                        />
                    </x-ui.field>
                </div>

                @if ($showUnitField)
                    <x-ui.field label="Sold By" name="unit" for="quickProductUnit" help="Piece for whole items. The others take quantities like 1.5.">
                        <x-ui.select wire:model.live="unit" id="quickProductUnit">
                            @foreach (QuantityUnit::cases() as $unitOption)
                                <option value="{{ $unitOption->value }}">{{ $unitOption->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif

                @if ($expiryEnabled)
                    <x-ui.field label="Shelf Life (days)" name="shelf_life_days" for="quickProductShelfLife" help="Optional. Pre-fills the expiry date on Stock In">
                        <x-ui.input wire:model="shelf_life_days" id="quickProductShelfLife" type="number" min="1" max="3650" step="1" />
                    </x-ui.field>
                @endif

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <x-ui.field label="Selling Price" name="price" for="quickProductPrice">
                        <x-ui.input wire:model="price" id="quickProductPrice" type="number" step="0.01" min="0" />
                    </x-ui.field>

                    <x-ui.field label="Cost Price" name="cost_price" for="quickProductCostPrice" help="Optional">
                        <x-ui.input wire:model="cost_price" id="quickProductCostPrice" type="number" step="0.01" min="0" />
                    </x-ui.field>

                    <x-ui.field :label="$formUnit->allowsDecimals() ? 'Stock Qty ('.$formUnit->symbol().')' : 'Stock Qty'" name="stock_quantity" for="quickProductStockQuantity">
                        <x-ui.input wire:model="stock_quantity" id="quickProductStockQuantity" type="number" :step="$formUnit->inputStep()" min="0" />
                    </x-ui.field>
                </div>

                @if (auth()->user()->canUseBarcodes())
                    <x-ui.field label="Barcode" name="barcode" for="quickProductBarcode" help="Optional — type or scan one, or generate a unique one">
                        <div class="flex gap-2">
                            <x-ui.input
                                wire:model="barcode"
                                id="quickProductBarcode"
                                autocomplete="off"
                                class="font-mono"
                                x-on:keydown.enter.prevent
                            />
                            <x-ui.button type="button" variant="secondary" wire:click="generateBarcode" wire:loading.attr="disabled" wire:target="generateBarcode" class="shrink-0">
                                Generate
                            </x-ui.button>
                        </div>
                    </x-ui.field>
                @endif
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" wire:click="close">
                    Cancel
                </x-ui.button>

                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">
                    Add Product
                </x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
