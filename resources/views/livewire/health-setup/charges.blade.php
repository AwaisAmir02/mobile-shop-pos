<?php

use App\Actions\HospitalSetup;
use App\Enums\BloodComponent;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * Health Setup › Charges: the flat fees billed without a doctor's price, the
 * emergency consultation and blood bank processing per component. Blank
 * means it isn't billed (the ER falls back to the doctor's own fee).
 */
new class extends Component
{
    use Toasts;

    public string $erFee = '';
    /** @var array<string, string> */
    public array $bloodFees = [];

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->erFee = $shop->er_fee !== null ? rtrim(rtrim((string) $shop->er_fee, '0'), '.') : '';
        $this->bloodFees = collect(BloodComponent::cases())->mapWithKeys(fn ($c) => [$c->value => (string) ($shop->blood_fees[$c->value] ?? '')])->all();
    }

    public function save(): void
    {
        try {
            HospitalSetup::saveCharges(Auth::user()->shop, $this->erFee, $this->bloodFees);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'er_fee' ? 'erFee' : str_replace('blood.', 'bloodFees.', $k) => $m])->all());

            return;
        }

        $this->toastSuccess('Charges saved.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return ['erOn' => $shop->usesTool(HealthTool::Emergency), 'bloodOn' => $shop->usesTool(HealthTool::BloodBank)];
    }
}; ?>

<form wire:submit="save" class="max-w-2xl space-y-6" data-charges-form>
    @if ($erOn)
        <x-ui.card>
            <h3 class="font-semibold text-ink">Emergency</h3>
            <p class="mb-3 text-sm text-ink-muted">Billed for each ER visit in place of the doctor's consultation fee. Left blank, the doctor's own fee is used.</p>
            <div class="w-full sm:w-48">
                <x-ui.field label="ER consultation fee" name="erFee" for="chEr"><x-ui.input type="number" step="0.01" min="0" wire:model="erFee" id="chEr" /></x-ui.field>
            </div>
        </x-ui.card>
    @endif
    @if ($bloodOn)
        <x-ui.card>
            <h3 class="font-semibold text-ink">Blood bank processing</h3>
            <p class="mb-3 text-sm text-ink-muted">Charged per unit issued (screening, grouping, cross-match and storage). Blood itself isn't sold. Blank isn't billed.</p>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach (BloodComponent::cases() as $c)
                    <x-ui.field :label="$c->label()" name="bloodFees.{{ $c->value }}" for="chB{{ $c->value }}">
                        <x-ui.input type="number" step="0.01" min="0" wire:model="bloodFees.{{ $c->value }}" id="chB{{ $c->value }}" />
                    </x-ui.field>
                @endforeach
            </div>
        </x-ui.card>
    @endif
    <div class="flex justify-end"><x-ui.button type="submit">Save charges</x-ui.button></div>
</form>
