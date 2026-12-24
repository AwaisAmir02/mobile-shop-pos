<?php

use App\Actions\SaleDispatches;
use App\Enums\WholesaleTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Sale;
use App\Models\SaleDispatch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The bilty on a sale page (WholesaleTool::Bilty): which transporter took the
 * goods, the bilty number and date, the vehicle and packages. Printed on the
 * invoice once recorded.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $saleId;

    public bool $editing = false;
    public string $transporter = '';
    public string $biltyNo = '';
    public string $biltyDate = '';
    public string $vehicleNo = '';
    public string $packages = '';

    public function mount(int $saleId): void
    {
        $this->saleId = $saleId;
    }

    public function edit(): void
    {
        $dispatch = SaleDispatch::where('sale_id', $this->saleId)->first();
        $this->transporter = (string) ($dispatch->transporter ?? '');
        $this->biltyNo = (string) ($dispatch->bilty_no ?? '');
        $this->biltyDate = $dispatch?->bilty_date?->toDateString() ?? now()->toDateString();
        $this->vehicleNo = (string) ($dispatch->vehicle_no ?? '');
        $this->packages = $dispatch?->packages ? (string) $dispatch->packages : '';
        $this->resetErrorBag();
        $this->editing = true;
    }

    public function save(): void
    {
        abort_unless(Auth::user()->hasAccessTo('sales') && Auth::user()->shop?->usesTool(WholesaleTool::Bilty), 403);
        $this->validate(['biltyDate' => ['nullable', 'date']], [], ['biltyDate' => 'bilty date']);

        try {
            SaleDispatches::record(Sale::findOrFail($this->saleId), [
                'transporter' => $this->transporter,
                'bilty_no' => $this->biltyNo,
                'bilty_date' => $this->biltyDate,
                'vehicle_no' => $this->vehicleNo,
                'packages' => $this->packages,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->editing = false;
        $this->toastSuccess('Bilty saved. It prints on the invoice.');
    }

    public function clear(): void
    {
        abort_unless(Auth::user()->hasAccessTo('sales') && Auth::user()->shop?->usesTool(WholesaleTool::Bilty), 403);
        SaleDispatches::clear(Sale::findOrFail($this->saleId));
        $this->editing = false;
    }

    public function with(): array
    {
        return ['dispatch' => SaleDispatch::where('sale_id', $this->saleId)->first()];
    }
}; ?>

<div class="rounded-xl border border-line px-4 py-3 text-sm" data-sale-transport>
    @if ($editing)
        <form wire:submit="save" class="space-y-3">
            <p class="font-semibold text-ink">Sent by transporter</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Transporter" name="transporter" for="transportName">
                    <x-ui.input wire:model="transporter" id="transportName" placeholder="e.g. Daewoo Cargo, Kohistan Goods" />
                </x-ui.field>
                <x-ui.field label="Bilty no." name="bilty_no" for="transportBilty" help="Optional"><x-ui.input wire:model="biltyNo" id="transportBilty" /></x-ui.field>
                <x-ui.field label="Bilty date" name="biltyDate" for="transportDate"><x-ui.input wire:model="biltyDate" id="transportDate" type="date" /></x-ui.field>
                <x-ui.field label="Vehicle no." name="vehicle_no" for="transportVehicle" help="Optional"><x-ui.input wire:model="vehicleNo" id="transportVehicle" class="uppercase" /></x-ui.field>
                <x-ui.field label="Packages" name="packages" for="transportPackages" help="Bags, cartons… Optional">
                    <x-ui.input wire:model="packages" id="transportPackages" type="number" min="1" step="1" />
                </x-ui.field>
            </div>
            <div class="flex justify-end gap-2">
                <x-ui.button size="sm" variant="secondary" wire:click="$set('editing', false)">Cancel</x-ui.button>
                <x-ui.button size="sm" type="submit">Save bilty</x-ui.button>
            </div>
        </form>
    @elseif ($dispatch)
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-ink-muted"><span class="font-semibold text-ink">Sent by</span> <span data-transport-summary>{{ $dispatch->summary() }}</span></p>
            <div class="flex gap-1">
                <x-ui.button size="sm" variant="ghost" wire:click="edit">Edit</x-ui.button>
                <x-ui.button size="sm" variant="danger-ghost" wire:click="clear" confirm="Remove this bilty from the sale?">Remove</x-ui.button>
            </div>
        </div>
    @else
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-ink-faint">Sent by a transporter? Record the bilty to print it on the invoice.</p>
            <x-ui.button size="sm" variant="secondary" wire:click="edit" data-add-bilty>Add bilty</x-ui.button>
        </div>
    @endif
</div>
