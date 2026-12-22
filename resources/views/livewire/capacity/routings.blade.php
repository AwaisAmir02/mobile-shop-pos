<?php

use App\Actions\Routings;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\RoutingStep;
use App\Models\WorkCentre;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Routings: the steps each product goes through, at which work centre, and the minutes each takes. */
new #[Layout('layouts.app')] #[Title('Routings')] class extends Component
{
    use Toasts;

    public string $productId = '';

    /** @var list<array{name: string, workCentreId: string, setup: string, perUnit: string}> */
    public array $rows = [];

    public function mount(): void
    {
        $this->rows = [$this->blankRow()];
    }

    public function edit(int $productId): void
    {
        $this->productId = (string) $productId;
        $this->load();
    }

    public function updatedProductId(): void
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

    public function moveUp(int $i): void
    {
        if ($i > 0 && isset($this->rows[$i])) {
            [$this->rows[$i - 1], $this->rows[$i]] = [$this->rows[$i], $this->rows[$i - 1]];
        }
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $product = Product::query()->findOrFail((int) $this->productId);
        $this->rows = array_values(array_filter($this->rows, fn (array $row) => trim($row['name']) !== '' || $row['workCentreId'] !== '')) ?: [$this->blankRow()];
        Routings::save($product, $this->rows);
        $this->toastSuccess(Routings::steps($product)->isEmpty() ? 'Routing removed.' : 'Routing saved.');
    }

    protected function load(): void
    {
        $this->resetErrorBag();
        $product = is_numeric($this->productId) ? Product::query()->find((int) $this->productId) : null;
        $steps = $product !== null ? Routings::steps($product) : collect();
        $this->rows = $steps->map(fn (RoutingStep $step) => [
            'name' => $step->name, 'workCentreId' => (string) $step->work_centre_id,
            'setup' => $this->number($step->setup_minutes), 'perUnit' => $this->number($step->minutes_per_unit),
        ])->all() ?: [$this->blankRow()];
    }

    protected function number(float|string|null $value): string
    {
        return $value === null ? '' : rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    protected function blankRow(): array
    {
        return ['name' => '', 'workCentreId' => '', 'setup' => '', 'perUnit' => ''];
    }

    public function with(): array
    {
        $counts = RoutingStep::query()->selectRaw('product_id, COUNT(*) as steps, SUM(minutes_per_unit) as per_unit')->groupBy('product_id')->get()->keyBy('product_id');

        return [
            'routed' => Product::query()->whereIn('id', $counts->keys())->orderBy('name')->get(['id', 'name'])
                ->map(fn (Product $product) => ['product' => $product, 'steps' => (int) $counts[$product->id]->steps, 'perUnit' => (float) $counts[$product->id]->per_unit]),
            'centres' => WorkCentre::query()->active()->orderBy('code')->get(['id', 'code', 'name']),
            'choices' => Product::query()->whereNull('archived_at')->where('type', '!=', 'sim')->orderBy('name')->limit(1000)->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="The steps a product goes through, for load and dates; costing stays as it is">Routings</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="capacity" label="Capacity sections" />

    @if ($centres->isEmpty())
        <x-ui.alert variant="warning" class="mb-4">Add your work centres first, then say which steps happen at each. <a href="{{ route('work-centres.index') }}" wire:navigate class="font-semibold underline">Work Centres</a></x-ui.alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-5">
        <div class="lg:col-span-2">
            @if ($routed->isEmpty())
                <x-ui.empty-state title="No routings yet" description="Choose a product and list its steps in order, like Cutting at CNC-1 then Painting at Paint line." />
            @else
                <x-ui.table stack :headers="['Product', 'Steps', 'Minutes a unit']" data-routings>
                    @foreach ($routed as $row)
                        <tr wire:key="routing-{{ $row['product']->id }}">
                            <td class="ui-cell-primary px-4 py-2.5 text-sm font-semibold">
                                <button type="button" wire:click="edit({{ $row['product']->id }})" class="text-left text-link hover:underline">{{ $row['product']->name }}</button>
                            </td>
                            <td data-label="Steps" class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['steps'] }}</td>
                            <td data-label="Minutes a unit" class="px-4 py-2.5 text-sm text-ink-muted">{{ rtrim(rtrim(number_format($row['perUnit'], 2), '0'), '.') }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <x-ui.card title="Steps for a product" class="lg:col-span-3">
            <form wire:submit="save" class="space-y-4 p-4" data-routing-form>
                <x-ui.field label="Product" name="productId" for="routingProduct">
                    <div wire:key="routing-product-{{ $productId }}">
                        <x-ui.select wire:model.live="productId" id="routingProduct">
                            <option value="">Choose…</option>
                            @foreach ($choices as $choice)
                                <option value="{{ $choice->id }}">{{ $choice->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.error :messages="$errors->get('steps')" />
                <div class="space-y-3">
                    @foreach ($rows as $i => $row)
                        <div class="space-y-2 rounded-lg border border-line p-3" wire:key="step-{{ $i }}" data-step>
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                <span class="text-xs font-semibold text-ink-faint">{{ $i + 1 }}.</span>
                                <div class="sm:flex-1"><x-ui.input wire:model="rows.{{ $i }}.name" placeholder="Step, like Cutting" aria-label="Step" maxlength="100" /></div>
                                <div class="sm:w-48">
                                    <select wire:model="rows.{{ $i }}.workCentreId" aria-label="Work centre" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                        <option value="">Where…</option>
                                        @foreach ($centres as $centre)
                                            <option value="{{ $centre->id }}">{{ $centre->code }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <div class="w-32"><x-ui.input wire:model="rows.{{ $i }}.setup" type="number" min="0" step="any" placeholder="Setup min" aria-label="Setup minutes" /></div>
                                <div class="w-32"><x-ui.input wire:model="rows.{{ $i }}.perUnit" type="number" min="0" step="any" placeholder="Min a unit" aria-label="Minutes a unit" /></div>
                                <span class="ml-auto flex gap-3">
                                    @if ($i > 0)
                                        <button type="button" wire:click="moveUp({{ $i }})" class="text-xs text-ink-faint hover:text-ink">Move up</button>
                                    @endif
                                    <button type="button" wire:click="dropRow({{ $i }})" class="text-xs text-ink-faint hover:text-danger">Remove</button>
                                </span>
                            </div>
                            <x-ui.error :messages="array_merge($errors->get('steps.'.$i.'.name'), $errors->get('steps.'.$i.'.workCentreId'), $errors->get('steps.'.$i.'.setup'), $errors->get('steps.'.$i.'.perUnit'))" />
                        </div>
                    @endforeach
                </div>
                <div class="flex flex-wrap justify-between gap-3">
                    <x-ui.button type="button" size="sm" variant="ghost" wire:click="addRow">Another step</x-ui.button>
                    <x-ui.button type="submit" :disabled="$productId === ''">Save routing</x-ui.button>
                </div>
                <p class="text-xs text-ink-faint">Setup is once per order; minutes a unit is for each one made. Clear every step and save to remove the routing.</p>
            </form>
        </x-ui.card>
    </div>
</div>
