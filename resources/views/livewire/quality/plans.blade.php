<?php

use App\Actions\InspectionPlans;
use App\Enums\CheckKind;
use App\Enums\InspectionStage;
use App\Livewire\Concerns\Toasts;
use App\Models\InspectionCheck;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Inspection plans: the checks each product is inspected against, on arrival and when made. */
new #[Layout('layouts.app')] #[Title('Inspection Plans')] class extends Component
{
    use Toasts;

    public string $productId = '';
    public string $stage = 'incoming';

    /** @var list<array{name: string, kind: string, min: string, max: string, unit: string}> */
    public array $rows = [];

    public function mount(): void
    {
        $this->rows = [$this->blankRow()];
    }

    public function edit(int $productId, string $stage): void
    {
        $this->productId = (string) $productId;
        $this->stage = $stage;
        $this->load();
    }

    public function updatedProductId(): void
    {
        $this->load();
    }

    public function updatedStage(): void
    {
        $this->load();
    }

    public function addRow(): void
    {
        $this->rows[] = $this->blankRow();
    }

    public function dropRow(int $i): void
    {
        unset($this->rows[$i]);
        $this->rows = array_values($this->rows) ?: [$this->blankRow()];
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $product = Product::query()->findOrFail((int) $this->productId);
        InspectionPlans::save($product, $this->stageCase(), $this->rows);
        $this->toastSuccess(InspectionPlans::checks($product, $this->stageCase())->isEmpty() ? 'Plan removed: it goes into stock unchecked.' : 'Plan saved.');
    }

    protected function load(): void
    {
        $this->resetErrorBag();
        $product = is_numeric($this->productId) ? Product::query()->find((int) $this->productId) : null;
        $checks = $product !== null ? InspectionPlans::checks($product, $this->stageCase()) : collect();
        $this->rows = $checks->map(fn (InspectionCheck $check) => [
            'name' => $check->name, 'kind' => $check->kind->value, 'unit' => (string) $check->unit,
            'min' => $check->min !== null ? (string) $check->min : '', 'max' => $check->max !== null ? (string) $check->max : '',
        ])->all() ?: [$this->blankRow()];
    }

    protected function stageCase(): InspectionStage
    {
        $stage = InspectionStage::tryFrom($this->stage) ?? InspectionStage::Incoming;

        return in_array($stage, InspectionPlans::stages(Auth::user()->shop), true) ? $stage : InspectionStage::Incoming;
    }

    protected function blankRow(): array
    {
        return ['name' => '', 'kind' => CheckKind::PassFail->value, 'min' => '', 'max' => '', 'unit' => ''];
    }

    public function with(): array
    {
        $plans = InspectionCheck::query()->selectRaw('product_id, stage, COUNT(*) as checks')->groupBy('product_id', 'stage')->get();
        $products = Product::query()->whereIn('id', $plans->pluck('product_id'))->orderBy('name')->get(['id', 'name']);

        return [
            'stages' => collect(InspectionPlans::stages(Auth::user()->shop))->mapWithKeys(fn (InspectionStage $stage) => [$stage->value => $stage->label()])->all(),
            'kinds' => CheckKind::cases(),
            'measure' => CheckKind::Measure->value,
            'planned' => $products->map(fn (Product $product) => [
                'product' => $product,
                'stages' => $plans->where('product_id', $product->id)->mapWithKeys(fn ($row) => [$row->stage->value => (int) $row->checks])->all(),
            ]),
            'stageLabels' => collect(InspectionStage::cases())->mapWithKeys(fn (InspectionStage $stage) => [$stage->value => $stage->label()])->all(),
            'choices' => Product::query()->whereNull('archived_at')->where('type', '!=', 'sim')->orderBy('name')->limit(1000)->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Only products with checks are inspected; the rest go into stock as always">Inspection Plans</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="quality" label="Quality sections" />

    <div class="grid gap-6 lg:grid-cols-5">
        <div class="lg:col-span-2">
            @if ($planned->isEmpty())
                <x-ui.empty-state title="No plans yet" description="Choose a product and add what to check: pass or fail, or a measurement with its limits." />
            @else
                <x-ui.table stack :headers="['Product', 'Checks']" data-plans>
                    @foreach ($planned as $row)
                        <tr wire:key="plan-{{ $row['product']->id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['product']->name }}</td>
                            <td data-label="Checks" class="px-4 py-2.5 text-sm">
                                @foreach ($row['stages'] as $stage => $count)
                                    <button type="button" wire:click="edit({{ $row['product']->id }}, '{{ $stage }}')" class="mr-3 text-link hover:underline">{{ $stageLabels[$stage] ?? $stage }}: {{ $count }}</button>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Checks for a product" class="lg:col-span-3">
            <form wire:submit="save" class="space-y-4 p-4" data-plan-form>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Product" name="productId" for="planProduct">
                        <div wire:key="plan-product-{{ $productId }}">
                            <x-ui.select wire:model.live="productId" id="planProduct">
                                <option value="">Choose…</option>
                                @foreach ($choices as $choice)
                                    <option value="{{ $choice->id }}">{{ $choice->name }}</option>
                                @endforeach
                            </x-ui.select>
                        </div>
                    </x-ui.field>
                    @if (count($stages) > 1)
                        <x-ui.segmented name="stage" wire:model.live="stage" :options="$stages" label="Checked" />
                    @endif
                </div>
                <x-ui.error :messages="$errors->get('checks')" />
                <div class="space-y-3">
                    @foreach ($rows as $i => $row)
                        <div class="space-y-2 rounded-lg border border-line p-3" wire:key="row-{{ $i }}">
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                <div class="sm:flex-1"><x-ui.input wire:model="rows.{{ $i }}.name" placeholder="Check, like Thickness" aria-label="Check" maxlength="100" /></div>
                                <div class="sm:w-56">
                                    <select wire:model.live="rows.{{ $i }}.kind" aria-label="How it is checked" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                        @foreach ($kinds as $kind)
                                            <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="button" wire:click="dropRow({{ $i }})" class="self-end text-xs text-ink-faint hover:text-danger sm:self-auto">Remove</button>
                            </div>
                            @if ($row['kind'] === $measure)
                                <div class="grid grid-cols-3 gap-2">
                                    <x-ui.input wire:model="rows.{{ $i }}.min" type="number" step="any" placeholder="Lowest" aria-label="Lowest" />
                                    <x-ui.input wire:model="rows.{{ $i }}.max" type="number" step="any" placeholder="Highest" aria-label="Highest" />
                                    <x-ui.input wire:model="rows.{{ $i }}.unit" placeholder="mm, kg, %" aria-label="Unit" maxlength="20" />
                                </div>
                            @endif
                            <x-ui.error :messages="array_merge($errors->get('checks.'.$i.'.kind'), $errors->get('checks.'.$i.'.min'), $errors->get('checks.'.$i.'.max'))" />
                        </div>
                    @endforeach
                </div>
                <div class="flex flex-wrap justify-between gap-3">
                    <x-ui.button type="button" size="sm" variant="ghost" wire:click="addRow">Another check</x-ui.button>
                    <x-ui.button type="submit" :disabled="$productId === ''">Save plan</x-ui.button>
                </div>
                <p class="text-xs text-ink-faint">Leave every check blank and save to remove the plan.</p>
            </form>
        </x-ui.card>
    </div>
</div>
