<?php

use App\Enums\ScaleBarcodeKind;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Volt\Component;

/**
 * Settings › Weighing scale (owner only, shops that scan barcodes and sell by
 * weight): the prefix the scale prints its labels with and what their value
 * is, so the register can read them (App\Support\ScaleBarcode).
 */
new class extends Component
{
    use Toasts;

    public string $prefix = '';
    public string $kind = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->prefix = $shop->scale_barcode_prefix !== null ? (string) $shop->scale_barcode_prefix : '';
        $this->kind = ($shop->scale_barcode_kind ?? ScaleBarcodeKind::Weight)->value;
    }

    public function save(): void
    {
        abort_unless(Auth::user()->is_owner && Auth::user()->shop->canReadScaleLabels(), 403);

        $this->validate([
            'prefix' => ['nullable', 'integer', 'between:20,29'],
            'kind' => ['required', Rule::enum(ScaleBarcodeKind::class)],
        ], ['prefix.between' => 'Scales print labels starting 20 to 29: use the one yours is set to.'], ['prefix' => 'prefix']);

        Auth::user()->shop->update([
            'scale_barcode_prefix' => $this->prefix !== '' ? (int) $this->prefix : null,
            'scale_barcode_kind' => ScaleBarcodeKind::from($this->kind),
        ]);
        $this->toastSuccess($this->prefix !== '' ? 'Saved. Scan a scale label at the register to try it.' : 'Scale labels are off.');
    }
}; ?>

<div class="max-w-2xl space-y-6" data-scale-settings>
    <form wire:submit="save" class="space-y-6">
        <x-ui.card title="Weighing scale labels" description="A label from your scale adds the item to the bill with its weight, no typing.">
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Label starts with" name="prefix" for="scalePrefix" help="20 to 29, as set on the scale. Blank: off">
                    <x-ui.input wire:model="prefix" id="scalePrefix" inputmode="numeric" maxlength="2" placeholder="e.g. 21" />
                </x-ui.field>
                <x-ui.field label="The label's number is" name="kind" for="scaleKind">
                    <x-ui.select wire:model="kind" id="scaleKind">
                        @foreach (ScaleBarcodeKind::cases() as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <div class="mt-4 space-y-2 text-sm text-ink-faint">
                <p>Give each loose item its scale code (PLU) as its barcode on Products, for example 42 or 00042. It must be sold by kg or litre.</p>
                <p>The label reads: the 2-digit start, the 5-digit item code, the 5-digit weight or price, and a check digit. 21 00042 01250 9 is item 42, 1.250 kg.</p>
            </div>
        </x-ui.card>

        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</div>
