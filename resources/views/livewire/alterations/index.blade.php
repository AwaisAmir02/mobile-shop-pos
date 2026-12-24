<?php

use App\Actions\Alterations;
use App\Actions\CreateCustomer;
use App\Enums\AlterationStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Alteration;
use App\Models\Customer;
use App\Models\ShopAccount;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Alterations (clothing shops, App\Actions\Alterations): garments in for
 * altering with what to do, the charge and the pickup date. Ready sends the
 * customer a WhatsApp from the shop's own phone; Collect bills the charge.
 */
new #[Layout('layouts.app')] #[Title('Alterations')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    public string $customerId = '';
    public string $newName = '';
    public string $newPhone = '';
    public string $description = '';
    public string $charge = '';
    public string $pickupOn = '';

    public ?int $collectingId = null;
    public string $collectMethod = 'cash';

    public function openForm(): void
    {
        $this->reset('customerId', 'newName', 'newPhone', 'description', 'charge', 'pickupOn');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'alteration-form');
    }

    public function save(): void
    {
        $this->validate([
            'customerId' => ['nullable', 'integer'],
            'newName' => [$this->customerId === '' ? 'required' : 'nullable', 'string', 'max:100'],
            'newPhone' => ['nullable', 'string', 'max:20'],
            'description' => ['required', 'string', 'max:255'],
            'charge' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'pickupOn' => ['nullable', 'date'],
        ], [], ['newName' => 'customer\'s name', 'pickupOn' => 'pickup date']);

        try {
            $customer = $this->customerId !== ''
                ? Customer::findOrFail((int) $this->customerId)
                : CreateCustomer::handle(trim($this->newName), trim($this->newPhone) ?: null);

            Alterations::create($customer, $this->description, (float) $this->charge, BatchExpiry::today(), $this->pickupOn ?: null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'alteration-form');
        $this->toastSuccess('Alteration taken in.');
    }

    public function markReady(int $id): void
    {
        $alteration = Alterations::markReady(Alteration::findOrFail($id));
        $link = Alterations::readyLink($alteration->load('customer'), (string) Auth::user()->shop->name);
        $this->toastSuccess('Marked ready.'.($link ? ' Tell the customer with the WhatsApp button.' : ''));
    }

    public function startCollect(int $id): void
    {
        $this->collectingId = $id;
        $this->collectMethod = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'alteration-collect');
    }

    public function collect(): void
    {
        $alteration = Alteration::findOrFail((int) $this->collectingId);
        $method = $this->collectMethod === 'unpaid' ? null : (is_numeric($this->collectMethod) ? 'account' : 'cash');

        try {
            $sale = Alterations::collect($alteration, (float) $alteration->charge, $method, is_numeric($this->collectMethod) ? (int) $this->collectMethod : null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'alteration-collect');
        $this->toastSuccess('Collected and billed as '.$sale->invoiceNumber().'.');
    }

    public function cancelAlteration(int $id): void
    {
        Alterations::cancel(Alteration::findOrFail($id));
        $this->toastSuccess('Alteration cancelled.');
    }

    public function with(): array
    {
        return [
            'alterations' => Alteration::query()->with(['customer', 'sale'])
                ->when(
                    $this->show === 'open',
                    fn ($q) => $q->whereIn('status', AlterationStatus::openValues())->orderByRaw('pickup_on IS NULL')->orderBy('pickup_on'),
                    fn ($q) => $q->whereNotIn('status', AlterationStatus::openValues())->latest('id')->limit(100),
                )
                ->get(),
            'customers' => Customer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'phone']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'collecting' => $this->collectingId ? Alteration::find($this->collectingId) : null,
            'shopName' => (string) Auth::user()->shop->name,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Garments in for altering, with the charge and when they're promised">Alterations</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Not collected', 'done' => 'Collected & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openForm" data-new-alteration>Take in an Alteration</x-ui.button>
    </div>

    @if ($alterations->isEmpty())
        <x-ui.empty-state title="No alterations here" description="Take one in with what needs doing, the charge and the pickup date." />
    @else
        <x-ui.table :headers="['Alteration', 'Customer', 'What to do', 'Pickup', 'Charge', '']" data-alterations>
            @foreach ($alterations as $alteration)
                <tr wire:key="alteration-{{ $alteration->id }}" data-alteration="{{ $alteration->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">
                        {{ $alteration->reference() }}
                        <span class="mt-0.5 block"><x-ui.badge :variant="$alteration->status->badge()">{{ $alteration->status->label() }}</x-ui.badge></span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $alteration->customer?->name }}<span class="block text-xs">{{ $alteration->customer?->phone }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $alteration->description }}<span class="block text-xs text-ink-faint">In {{ $alteration->received_on->format('d M') }}</span></td>
                    <td @class(['px-4 py-2.5 text-sm', 'font-semibold text-danger' => $alteration->isLate(), 'text-ink-muted' => ! $alteration->isLate()])>
                        {{ $alteration->pickup_on?->format('d M Y') ?? '—' }}
                        @if ($alteration->isLate())
                            <span class="block text-xs">Late</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">Rs {{ number_format((float) $alteration->charge, 0) }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        <div class="flex flex-wrap justify-end gap-1">
                            @if ($alteration->status === AlterationStatus::Received)
                                <x-ui.button size="sm" variant="ghost" wire:click="markReady({{ $alteration->id }})" data-ready="{{ $alteration->id }}">Ready</x-ui.button>
                            @endif
                            @if ($alteration->status === AlterationStatus::Ready && ($link = Alterations::readyLink($alteration, $shopName)))
                                <x-ui.button size="sm" variant="ghost" href="{{ $link }}" target="_blank" rel="noopener" data-ready-whatsapp>WhatsApp</x-ui.button>
                            @endif
                            @if ($alteration->status->isOpen())
                                <x-ui.button size="sm" wire:click="startCollect({{ $alteration->id }})" data-collect="{{ $alteration->id }}">Collect</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="cancelAlteration({{ $alteration->id }})" confirm="Cancel {{ $alteration->reference() }}?">Cancel</x-ui.button>
                            @elseif ($alteration->sale)
                                <a href="{{ route('sales.show', $alteration->sale) }}" wire:navigate class="text-xs font-semibold text-link">{{ $alteration->sale->invoiceNumber() }}</a>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="alteration-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Take in an alteration</h2>
            <x-ui.field label="Customer" name="customerId" for="alterationCustomer">
                <select wire:model.live="customerId" id="alterationCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">New customer…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($customerId === '')
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Name" name="newName" for="alterationNewName"><x-ui.input wire:model="newName" id="alterationNewName" /></x-ui.field>
                    <x-ui.field label="Mobile" name="newPhone" for="alterationNewPhone" help="For the ready message">
                        <x-ui.input wire:model="newPhone" id="alterationNewPhone" inputmode="tel" />
                    </x-ui.field>
                </div>
            @endif
            <x-ui.field label="What needs altering" name="description" for="alterationDescription">
                <x-ui.input wire:model="description" id="alterationDescription" placeholder="Shalwar hem 2 inches up, kameez taken in at the waist" />
            </x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Charge (Rs)" name="charge" for="alterationCharge"><x-ui.input wire:model="charge" id="alterationCharge" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Pickup on" name="pickupOn" for="alterationPickup" help="Optional"><x-ui.input wire:model="pickupOn" id="alterationPickup" type="date" /></x-ui.field>
            </div>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'alteration-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Take in</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="alteration-collect" max-width="sm">
        <form wire:submit="collect" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Collect {{ $collecting?->reference() }}</h2>
            @if ($collecting)
                <p class="text-sm text-ink-muted">Charge Rs {{ number_format((float) $collecting->charge, 0) }}, billed to the customer as one line.</p>
            @endif
            <x-ui.field label="Paid by" name="collectMethod" for="alterationCollectMethod">
                <select wire:model="collectMethod" id="alterationCollectMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="cash">Cash</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">Card / wallet: {{ $account->name }}</option>
                    @endforeach
                    <option value="unpaid">On their account</option>
                </select>
            </x-ui.field>
            <x-ui.error :messages="$errors->get('amountPaid')" />
            <x-ui.error :messages="$errors->get('alteration')" />
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'alteration-collect' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Collect & bill</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
