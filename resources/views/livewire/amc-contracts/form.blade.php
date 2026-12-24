<?php

use App\Actions\AmcContracts;
use App\Enums\AmcCover;
use App\Enums\JobItemKind;
use App\Enums\RecordStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\AmcContract;
use App\Models\Customer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * New / edit maintenance contract: the customer and their unit, the period,
 * how many visits, what it covers and its price. It is billed from its page.
 */
new #[Layout('layouts.app')] #[Title('Maintenance Contract')] class extends Component
{
    use Toasts;

    #[Locked]
    public ?int $contractId = null;
    #[Locked]
    public bool $billed = false;
    public string $customerId = '';
    public string $unitKind = 'ac';
    public string $unitLabel = '';
    public array $unitDetails = [];
    public string $startsOn = '';
    public string $endsOn = '';
    public string $visitsIncluded = '';
    public array $covers = ['labour', 'visit'];
    public string $price = '';
    public string $notes = '';

    public function mount(): void
    {
        $contract = ($id = request()->query('contract')) ? AmcContract::findOrFail((int) $id) : null;
        if ($contract === null) {
            $this->customerId = ctype_digit((string) request()->query('customer')) ? (string) request()->query('customer') : '';
            $this->startsOn = now('Asia/Karachi')->toDateString();
            $this->endsOn = now('Asia/Karachi')->addYear()->subDay()->toDateString();
            if (($renew = request()->query('renew')) && ($old = AmcContract::find((int) $renew))) {
                $this->renewFrom($old);
            }

            return;
        }
        abort_if($contract->status === RecordStatus::Cancelled, 404);
        $this->contractId = $contract->id;
        $this->billed = $contract->sale_id !== null;
        $this->customerId = (string) $contract->customer_id;
        $this->unitKind = $contract->unit_kind->value;
        $this->unitLabel = $contract->unit_label;
        $this->unitDetails = $contract->unit_details ?? [];
        $this->startsOn = $contract->starts_on->toDateString();
        $this->endsOn = $contract->ends_on->toDateString();
        $this->visitsIncluded = (string) ($contract->visits_included ?? '');
        $this->covers = $contract->covers;
        $this->price = (string) (float) $contract->price;
        $this->notes = (string) $contract->notes;
    }

    /** Renewing: the same unit and terms for the year after it ends (or from today, if it ended long ago). */
    protected function renewFrom(AmcContract $old): void
    {
        $start = $old->ends_on->copy()->addDay()->max(now('Asia/Karachi')->startOfDay());
        [$this->customerId, $this->unitKind, $this->unitLabel] = [(string) $old->customer_id, $old->unit_kind->value, $old->unit_label];
        [$this->unitDetails, $this->covers, $this->price] = [$old->unit_details ?? [], $old->covers, (string) (float) $old->price];
        $this->visitsIncluded = (string) ($old->visits_included ?? '');
        $this->notes = (string) $old->notes;
        $this->startsOn = $start->toDateString();
        $this->endsOn = $start->copy()->addYear()->subDay()->toDateString();
    }

    public function updatedCustomerId(): void
    {
        if ($this->customerId === '__create__') {
            $this->customerId = '';
            $this->dispatch('open-modal', name: 'quick-create-customer');
        }
    }

    #[On('customer-created')]
    public function onCustomerCreated(int $customerId): void
    {
        $this->customerId = (string) $customerId;
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $input = [
            'customer_id' => $this->customerId, 'unit_kind' => $this->unitKind, 'unit_label' => $this->unitLabel, 'unit_details' => $this->unitDetails,
            'starts_on' => $this->startsOn, 'ends_on' => $this->endsOn, 'visits_included' => $this->visitsIncluded !== '' ? $this->visitsIncluded : null,
            'covers' => array_values($this->covers), 'price' => $this->price, 'notes' => $this->notes,
        ];
        $keys = ['customer_id' => 'customerId', 'unit_kind' => 'unitKind', 'unit_label' => 'unitLabel', 'starts_on' => 'startsOn', 'ends_on' => 'endsOn',
            'visits_included' => 'visitsIncluded', 'covers' => 'covers', 'price' => 'price', 'notes' => 'notes'];
        try {
            $contract = AmcContracts::save($input, Auth::user()->shop_id, $this->contractId ? AmcContract::findOrFail($this->contractId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$keys[preg_replace('/\..*$/', '', $k)] ?? $k => $m])->all());

            return;
        }
        $this->toastSuccess($this->contractId ? 'Saved.' : $contract->number().' created. Bill it to start the cover.');
        $this->redirectRoute('amc-contracts.show', $contract, navigate: true);
    }

    public function with(): array
    {
        return [
            'customers' => Customer::query()->orderBy('name')->get(['id', 'name', 'phone']),
            'kind' => JobItemKind::tryFrom($this->unitKind) ?? JobItemKind::Other,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ $contractId ? route('amc-contracts.show', $contractId) : route('amc-contracts.index') }}"
            back-label="{{ $contractId ? 'Contract' : 'Maintenance Contracts' }}">{{ $contractId ? 'Edit Contract' : 'New Maintenance Contract' }}</x-ui.page-header>
    </x-slot>

    <form wire:submit="save" class="space-y-6" data-amc-form>
        <x-ui.card title="Customer & unit">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <x-ui.field label="Customer" name="customerId" for="amcCustomer" required class="sm:col-span-3" :help="$billed ? 'Billed, so it can\'t change' : null">
                    @if ($billed)
                        <x-ui.input id="amcCustomer" :value="$customers->firstWhere('id', (int) $customerId)?->name" disabled />
                    @else
                        <x-ui.select wire:model.live="customerId" id="amcCustomer">
                            <option value="">Choose…</option>
                            <option value="__create__">+ New Customer</option>
                            @foreach ($customers as $customer)
                                <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                            @endforeach
                        </x-ui.select>
                    @endif
                </x-ui.field>
                <x-ui.field label="Kind" name="unitKind" for="amcKind">
                    <x-ui.select wire:model.live="unitKind" id="amcKind">
                        @foreach (JobItemKind::cases() as $option)
                            <option value="{{ $option->value }}">{{ $option->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="What it is" name="unitLabel" for="amcLabel" class="sm:col-span-2" required>
                    <x-ui.input wire:model="unitLabel" id="amcLabel" placeholder="e.g. Haier 1.5 ton split, office generator" />
                </x-ui.field>
                @foreach ($kind->fields() as $key => $label)
                    <x-ui.field :label="$label" name="unitDetails.{{ $key }}" for="amc{{ $key }}"><x-ui.input wire:model="unitDetails.{{ $key }}" id="amc{{ $key }}" /></x-ui.field>
                @endforeach
            </div>
        </x-ui.card>

        <x-ui.card title="Cover">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-4">
                <x-ui.field label="Starts" name="startsOn" for="amcStarts" required><x-ui.input type="date" wire:model="startsOn" id="amcStarts" /></x-ui.field>
                <x-ui.field label="Ends" name="endsOn" for="amcEnds" required><x-ui.input type="date" wire:model="endsOn" id="amcEnds" /></x-ui.field>
                <x-ui.field label="Visits included" name="visitsIncluded" for="amcVisits" help="Blank for as many as needed">
                    <x-ui.input type="number" min="1" max="365" wire:model="visitsIncluded" id="amcVisits" placeholder="e.g. 4" />
                </x-ui.field>
                <x-ui.field label="Price (Rs)" name="price" for="amcPrice" required :help="$billed ? 'Billed, so it can\'t change' : null">
                    <x-ui.input type="number" min="0" step="0.01" wire:model="price" id="amcPrice" :disabled="$billed" />
                </x-ui.field>
            </div>
            <fieldset class="mt-4">
                <legend class="text-sm font-semibold text-ink">It covers</legend>
                <p class="text-xs text-ink-faint">On a job raised under it these are billed at nothing; everything else is charged as usual.</p>
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-2" data-amc-covers>
                    @foreach (AmcCover::cases() as $cover)
                        <x-ui.checkbox wire:model="covers" :value="$cover->value" :label="$cover->label()" />
                    @endforeach
                </div>
                <x-ui.error :messages="$errors->get('covers')" />
            </fieldset>
            <x-ui.field label="Note" name="notes" for="amcNotes" class="mt-4" help="Optional, e.g. filters cleaned every visit; gas top-up charged">
                <x-ui.input wire:model="notes" id="amcNotes" maxlength="1000" />
            </x-ui.field>
        </x-ui.card>

        <div class="flex justify-end"><x-ui.button type="submit" size="lg" data-save-amc>{{ $contractId ? 'Save' : 'Create Contract' }}</x-ui.button></div>
    </form>

    <livewire:customers.quick-create />
</div>
