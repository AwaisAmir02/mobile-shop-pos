<?php

use App\Enums\ShopTerm;
use App\Actions\ImportShipments;
use App\Actions\LandedCosts;
use App\Enums\LandedChargeKind;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\ImportShipment;
use App\Models\LandedCharge;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One import shipment (Company group P2): its tracking (LC, bill of lading,
 * vessel, dates), the receipts made against it, and the landed charges
 * (duty, clearing, freight) spread into the cost of what it brought in.
 */
new #[Layout('layouts.app')] #[Title('Shipment')] class extends Component
{
    use ChoosesPaymentSource, Toasts;

    public int $shipmentId;

    /** @var array<string, string> */
    public array $tracking = [];

    public string $chargeKind = 'duty';
    public string $chargeLabel = '';
    public string $chargeAmount = '';
    public string $chargePaidOn = '';
    public string $cancelReason = '';

    public function mount(ImportShipment $shipment): void
    {
        $this->shipmentId = $shipment->id;
        $this->fillTracking($shipment);
        $this->chargePaidOn = now()->toDateString();
    }

    protected function shipment(): ImportShipment
    {
        return ImportShipment::query()->with('purchaseOrder.vendor')->findOrFail($this->shipmentId);
    }

    protected function fillTracking(ImportShipment $shipment): void
    {
        foreach (ImportShipments::FIELDS as $field) {
            $value = $shipment->{$field};
            $this->tracking[$field] = $value instanceof \Carbon\CarbonInterface ? $value->toDateString() : (string) ($value ?? '');
        }
    }

    protected function canManage(): bool
    {
        return Auth::user()->hasAccessTo('purchase-orders');
    }

    public function saveTracking(): void
    {
        abort_unless($this->canManage(), 403);

        $shipment = ImportShipments::update($this->shipment(), $this->tracking);
        $this->fillTracking($shipment);
        $this->toastSuccess('Shipment saved.');
    }

    public function addCharge(): void
    {
        abort_unless($this->canManage(), 403);

        LandedCosts::record($this->shipment(), $this->chargeKind, $this->chargeLabel, $this->chargeAmount, $this->chargePaidOn, (string) $this->paidFrom, Auth::id());
        $this->reset(['chargeLabel', 'chargeAmount']);
        $this->paidFrom = 'cash';
        $this->toastSuccess('Charge recorded and spread into the stock.');
    }

    public function cancelCharge(int $chargeId): void
    {
        abort_unless($this->canManage(), 403);

        LandedCosts::cancel(LandedCharge::query()->where('import_shipment_id', $this->shipmentId)->findOrFail($chargeId), $this->cancelReason ?: null, Auth::id());
        $this->toastSuccess('Charge taken back out.');
    }

    public function cancelShipment(): void
    {
        abort_unless($this->canManage(), 403);

        ImportShipments::cancel($this->shipment());
        session()->flash('status', 'Shipment cancelled.');
        $this->redirectRoute('import-shipments.index', navigate: true);
    }

    public function with(): array
    {
        $shipment = $this->shipment();

        return [
            'shipment' => $shipment,
            'summary' => LandedCosts::summary($shipment),
            'grns' => $shipment->grns()->with('lines')->get(),
            'charges' => $shipment->charges()->with('shopAccount')->get(),
            'kinds' => LandedChargeKind::cases(),
            'canManage' => $this->canManage(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('import-shipments.index') }}" back-label="Import Shipments" :subtitle="$shipment->stage().' · '.($shipment->purchaseOrder?->number() ?? '').' · '.($shipment->purchaseOrder?->vendor?->name ?? '')">Shipment {{ $shipment->reference() }}</x-ui.page-header>
    </x-slot>

    <x-ui.error :messages="$errors->get('shipment')" class="mb-4" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <x-ui.card title="Tracking" class="lg:col-span-1" data-shipment-tracking>
            <form wire:submit="saveTracking" class="space-y-3">
                <x-ui.field label="Your reference" name="reference" for="trReference" help="Optional"><x-ui.input wire:model="tracking.reference" id="trReference" :disabled="! $canManage" /></x-ui.field>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="LC number" name="lc_number" for="trLc"><x-ui.input wire:model="tracking.lc_number" id="trLc" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="LC opened" name="lc_date" for="trLcDate"><x-ui.input wire:model="tracking.lc_date" id="trLcDate" type="date" :disabled="! $canManage" /></x-ui.field>
                </div>
                <x-ui.field label="LC bank" name="lc_bank" for="trLcBank"><x-ui.input wire:model="tracking.lc_bank" id="trLcBank" :disabled="! $canManage" /></x-ui.field>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Bill of lading" name="bl_number" for="trBl"><x-ui.input wire:model="tracking.bl_number" id="trBl" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="Vessel" name="vessel" for="trVessel"><x-ui.input wire:model="tracking.vessel" id="trVessel" :disabled="! $canManage" /></x-ui.field>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Containers" name="containers" for="trContainers"><x-ui.input wire:model="tracking.containers" id="trContainers" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="Port" name="port" for="trPort"><x-ui.input wire:model="tracking.port" id="trPort" :disabled="! $canManage" /></x-ui.field>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Shipped" name="shipped_on" for="trShipped"><x-ui.input wire:model="tracking.shipped_on" id="trShipped" type="date" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="Expected" name="expected_on" for="trExpected"><x-ui.input wire:model="tracking.expected_on" id="trExpected" type="date" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="Arrived" name="arrived_on" for="trArrived"><x-ui.input wire:model="tracking.arrived_on" id="trArrived" type="date" :disabled="! $canManage" /></x-ui.field>
                    <x-ui.field label="Cleared" name="cleared_on" for="trCleared"><x-ui.input wire:model="tracking.cleared_on" id="trCleared" type="date" :disabled="! $canManage" /></x-ui.field>
                </div>
                <x-ui.field label="Spread charges by" name="allocation_basis" for="trBasis" help="Fixed once a charge is spread">
                    <select wire:model="tracking.allocation_basis" id="trBasis" @disabled(! $canManage) class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="value">Value of the goods</option>
                        <option value="quantity">Quantity</option>
                    </select>
                </x-ui.field>
                <x-ui.field label="Note" name="note" for="trNote" help="Optional"><x-ui.input wire:model="tracking.note" id="trNote" :disabled="! $canManage" /></x-ui.field>
                @if ($canManage)
                    <div class="flex flex-wrap gap-2">
                        <x-ui.button type="submit" size="sm">Save</x-ui.button>
                        @if ($grns->isEmpty() && $charges->where('status', \App\Enums\RecordStatus::Active)->isEmpty())
                            <x-ui.button type="button" size="sm" variant="danger-outline" wire:click="cancelShipment" confirm="Nothing was received on it, so nothing else changes." confirm-title="Cancel this shipment?" confirm-label="Cancel Shipment">Cancel Shipment</x-ui.button>
                        @endif
                    </div>
                @endif
            </form>
        </x-ui.card>

        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Landed cost" :description="'Goods Rs '.number_format($summary['goods'], 2).' at what the vendor charged, plus Rs '.number_format($summary['charges'], 2).' to land them.'" :padding="false" data-landed-cost>
                @if ($summary['byBatch'] === [])
                    <p class="px-5 py-4 text-sm text-ink-faint">Nothing received on this shipment yet. Receive goods from its purchase order and choose this shipment.</p>
                @else
                    <x-ui.table stack :headers="['Product', 'Quantity', 'Unit cost bought', 'Import charges', 'Unit cost landed']">
                        @foreach ($summary['byBatch'] as $row)
                            <x-ui.table-row wire:key="landed-batch-{{ $row['batch']->id }}">
                                <x-ui.table-cell primary class="font-medium text-ink">{{ $row['batch']->product_name }}</x-ui.table-cell>
                                <x-ui.table-cell label="Quantity">{{ $row['batch']->unit->amount($row['batch']->quantity) }}</x-ui.table-cell>
                                <x-ui.table-cell label="Unit cost bought">Rs {{ number_format($row['unitBefore'], 2) }}@if ($row['batch']->currency)<span class="block text-xs text-ink-faint">{{ $row['batch']->currency->format((float) $row['batch']->foreign_total) }} at {{ rtrim(rtrim(number_format((float) $row['batch']->exchange_rate, 4), '0'), '.') }}</span>@endif</x-ui.table-cell>
                                <x-ui.table-cell label="Import charges">Rs {{ number_format($row['landed'], 2) }}</x-ui.table-cell>
                                <x-ui.table-cell label="Unit cost landed" class="font-semibold text-ink">Rs {{ number_format($row['unitNow'], 2) }}</x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>

            <x-ui.card title="Import charges" description="Paid to land the goods. Each is spread over what arrived and leaves the cash or account it was paid from. The share of units already sold goes to Inventory Adjustments." :padding="false" data-landed-charges>
                <x-ui.error :messages="$errors->get('charge')" class="mx-5 mt-3" />
                @if ($charges->isEmpty())
                    <p class="px-5 py-4 text-sm text-ink-faint">No charges yet.</p>
                @else
                    <x-ui.table stack :headers="['Charge', 'Paid', 'From', 'Amount', '']">
                        @foreach ($charges as $charge)
                            <x-ui.table-row wire:key="landed-charge-{{ $charge->id }}">
                                <x-ui.table-cell primary class="font-medium {{ $charge->isCancelled() ? 'text-ink-faint line-through' : 'text-ink' }}">{{ $charge->description() }}</x-ui.table-cell>
                                <x-ui.table-cell label="Paid">{{ $charge->paid_on->format('d M Y') }}</x-ui.table-cell>
                                <x-ui.table-cell label="From">{{ $charge->shopAccount?->name ?? 'Cash' }}</x-ui.table-cell>
                                <x-ui.table-cell label="Amount">Rs {{ number_format((float) $charge->amount, 2) }}</x-ui.table-cell>
                                <x-ui.table-cell class="text-right">
                                    @if ($canManage && ! $charge->isCancelled())
                                        <x-ui.button size="sm" variant="danger-ghost" wire:click="cancelCharge({{ $charge->id }})" confirm="The batches go back to their cost without it, and the payment leaves Cash &amp; Balances." confirm-title="Take this charge back out?" confirm-label="Cancel Charge">Cancel</x-ui.button>
                                    @elseif ($charge->isCancelled())
                                        <span class="text-xs text-ink-faint">Cancelled</span>
                                    @endif
                                </x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                @endif

                @if ($canManage)
                    <form wire:submit="addCharge" class="grid grid-cols-1 gap-3 border-t border-line px-5 py-4 sm:grid-cols-3 sm:items-start" data-landed-charge-form>
                        <x-ui.field label="Charge" name="chargeKind" for="chargeKind">
                            <select wire:model="chargeKind" id="chargeKind" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                @foreach ($kinds as $kind)
                                    <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                @endforeach
                            </select>
                        </x-ui.field>
                        <x-ui.field label="Detail" name="chargeLabel" for="chargeLabel" help="Optional: GD number, agent"><x-ui.input wire:model="chargeLabel" id="chargeLabel" maxlength="100" /></x-ui.field>
                        <x-ui.field label="Amount (Rs)" name="chargeAmount" for="chargeAmount"><x-ui.input wire:model="chargeAmount" id="chargeAmount" type="number" min="0" step="0.01" /></x-ui.field>
                        <x-ui.field label="Paid on" name="chargePaidOn" for="chargePaidOn"><x-ui.input wire:model="chargePaidOn" id="chargePaidOn" type="date" max="{{ now()->toDateString() }}" /></x-ui.field>
                        <x-ledger.paid-from :value="$paidFrom" blank="Choose" />
                        <div class="sm:pt-7">
                            <x-ui.error :messages="$errors->get('chargePaidFrom')" class="mb-2" />
                            <x-ui.button type="submit" size="sm" wire:loading.attr="disabled" wire:target="addCharge">Add Charge</x-ui.button>
                        </div>
                    </form>
                @endif
            </x-ui.card>

            <x-ui.card title="Received on this shipment" :padding="false">
                @if ($grns->isEmpty())
                    <p class="px-5 py-4 text-sm text-ink-faint">Nothing yet.</p>
                @else
                    <x-ui.table stack :headers="['Receipt', 'Received', 'Products']">
                        @foreach ($grns as $grn)
                            <x-ui.table-row wire:key="shipment-grn-{{ $grn->id }}">
                                <x-ui.table-cell primary class="font-medium text-ink">{{ $grn->number() }}</x-ui.table-cell>
                                <x-ui.table-cell label="Received">{{ $grn->received_on->format('d M Y') }}</x-ui.table-cell>
                                <x-ui.table-cell label="Products">{{ $grn->lines->map(fn ($line) => $line->product_name.' × '.$line->unit->amount($line->quantity))->implode(', ') }}</x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                @endif
                @if ($shipment->purchaseOrder)
                    <p class="px-5 py-3 text-sm"><a href="{{ route('purchase-orders.show', $shipment->purchaseOrder->id) }}" wire:navigate class="font-semibold text-link hover:underline">Open {{ $shipment->purchaseOrder->number() }}</a></p>
                @endif
            </x-ui.card>
        </div>
    </div>
</div>
