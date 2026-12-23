<?php

use App\Actions\HealthSetup;
use App\Enums\LabKind;
use App\Livewire\Concerns\Toasts;
use App\Models\LabTest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** Health Setup › Tests: what the lab offers, its price, and the parameters a result is entered by, with reference ranges. */
new class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $testName = '';
    public string $kind = 'lab';
    public string $sample = '';
    public string $price = '';
    public bool $active = true;

    /** @var list<array<string, string>> */
    public array $parameters = [];

    public function openCreate(): void
    {
        $this->reset(['editingId', 'testName', 'sample', 'price']);
        $this->kind = LabKind::Lab->value;
        $this->active = true;
        $this->parameters = [self::blank()];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'test-form');
    }

    public function openEdit(int $id): void
    {
        $test = LabTest::with('parameters')->findOrFail($id);
        $this->editingId = $test->id;
        $this->testName = $test->name;
        $this->kind = $test->kind->value;
        $this->sample = (string) $test->sample;
        $this->price = rtrim(rtrim((string) $test->price, '0'), '.');
        $this->active = $test->is_active;
        $trim = fn ($v) => $v === null ? '' : rtrim(rtrim((string) $v, '0'), '.');
        $this->parameters = $test->parameters->map(fn ($p) => ['name' => $p->name, 'unit' => (string) $p->unit, 'range_low' => $trim($p->range_low),
            'range_high' => $trim($p->range_high), 'range_text' => (string) $p->range_text])->all() ?: [self::blank()];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'test-form');
    }

    public function addParameter(): void
    {
        $this->parameters[] = self::blank();
    }

    public function removeParameter(int $i): void
    {
        unset($this->parameters[$i]);
        $this->parameters = array_values($this->parameters);
    }

    public function save(): void
    {
        $this->validate(['price' => ['nullable', 'numeric', 'min:0'], 'parameters.*.range_low' => ['nullable', 'numeric'], 'parameters.*.range_high' => ['nullable', 'numeric']]);

        try {
            HealthSetup::saveTest(Auth::user()->shop_id, ['name' => $this->testName, 'kind' => $this->kind, 'sample' => $this->sample, 'price' => $this->price ?: 0, 'is_active' => $this->active],
                $this->parameters, $this->editingId ? LabTest::findOrFail($this->editingId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'test-form');
        $this->toastSuccess('Test saved. Tests already ordered keep the ranges they were ordered with.');
    }

    protected static function blank(): array
    {
        return ['name' => '', 'unit' => '', 'range_low' => '', 'range_high' => '', 'range_text' => ''];
    }

    public function with(): array
    {
        return ['tests' => LabTest::query()->withCount('parameters')->orderBy('name')->get()];
    }
}; ?>

<x-ui.card class="p-5">
    <div class="mb-3 flex items-center justify-between">
        <h3 class="font-semibold text-ink">Tests</h3>
        <x-ui.button size="sm" wire:click="openCreate" data-add-test>Add test</x-ui.button>
    </div>
    <p class="mb-3 text-xs text-ink-muted">Reference ranges are your lab's own: the starter tests have none, so type in the ranges your analyser reports.</p>
    @foreach ($tests as $test)
        <div class="flex items-center justify-between border-b border-line py-2 text-sm last:border-0" wire:key="t-{{ $test->id }}">
            <span><strong>{{ $test->name }}</strong> <span class="text-ink-faint">{{ $test->kind->label() }}{{ $test->sample ? ' · '.$test->sample : '' }} · {{ $test->parameters_count }} {{ str('parameter')->plural($test->parameters_count) }}</span></span>
            <span class="flex items-center gap-3">Rs {{ number_format((float) $test->price) }} @unless ($test->is_active)<x-ui.badge>Off</x-ui.badge>@endunless
                <x-ui.button size="sm" variant="ghost" wire:click="openEdit({{ $test->id }})">Edit</x-ui.button></span>
        </div>
    @endforeach

    <x-ui.modal name="test-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit test' : 'Add a test' }}</h2>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <x-ui.field label="Name" name="testName" for="testName" class="col-span-2"><x-ui.input wire:model="testName" id="testName" /></x-ui.field>
                <x-ui.field label="Kind" name="kind" for="testKind">
                    <x-ui.select wire:model="kind" id="testKind">
                        @foreach (LabKind::cases() as $k)
                            <option value="{{ $k->value }}">{{ $k->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Price" name="price" for="testPrice"><x-ui.input type="number" min="0" wire:model="price" id="testPrice" /></x-ui.field>
                <x-ui.field label="Sample" name="sample" for="testSample"><x-ui.input wire:model="sample" id="testSample" placeholder="Blood, urine…" /></x-ui.field>
            </div>
            <div class="space-y-2">
                <p class="text-sm font-semibold">Parameters <span class="font-normal text-ink-faint">(none for a radiology report written as text)</span></p>
                @foreach ($parameters as $i => $p)
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-12" wire:key="p-{{ $i }}">
                        <x-ui.input wire:model="parameters.{{ $i }}.name" placeholder="Haemoglobin" class="col-span-2 sm:col-span-4" aria-label="Parameter" />
                        <x-ui.input wire:model="parameters.{{ $i }}.unit" placeholder="g/dL" class="sm:col-span-2" aria-label="Unit" />
                        <x-ui.input wire:model="parameters.{{ $i }}.range_low" placeholder="Low" class="sm:col-span-2" aria-label="Low" />
                        <x-ui.input wire:model="parameters.{{ $i }}.range_high" placeholder="High" class="sm:col-span-2" aria-label="High" />
                        <x-ui.input wire:model="parameters.{{ $i }}.range_text" placeholder="or Negative" class="sm:col-span-1" aria-label="Text range" />
                        <button type="button" wire:click="removeParameter({{ $i }})" class="text-sm text-ink-faint hover:text-danger" aria-label="Remove">✕</button>
                    </div>
                @endforeach
                <button type="button" wire:click="addParameter" class="text-sm text-link hover:underline">+ Add a parameter</button>
            </div>
            <x-ui.error :messages="collect($errors->getMessages())->flatten()->all()" />
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="active" class="rounded border-line-strong"> Offered</label>
            <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</x-ui.card>
