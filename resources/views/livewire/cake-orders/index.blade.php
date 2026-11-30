<?php

use App\Actions\CakeOrders;
use App\Actions\CreateCustomer;
use App\Enums\CakeOrderStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CakeOrder;
use App\Models\Customer;
use App\Models\ShopAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Cake orders (Food group P1, bakery): pre-orders with size, flavour, the
 * message on the cake, pickup time, the agreed price and an advance (held as
 * the customer's deposit). Collect bills it, the advance paying its part.
 */
new #[Layout('layouts.app')] #[Title('Cake Orders')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    public string $customerId = '';
    public string $newName = '';
    public string $newPhone = '';
    public string $size = '';
    public string $flavour = '';
    public string $message = '';
    public string $designNote = '';
    public string $pickupAt = '';
    public string $price = '';
    public string $deposit = '';
    public string $depositMethod = 'cash';

    public ?int $collectingId = null;
    public string $collectMethod = 'cash';

    public function openBooking(): void
    {
        $this->reset('customerId', 'newName', 'newPhone', 'size', 'flavour', 'message', 'designNote', 'pickupAt', 'price', 'deposit');
        $this->depositMethod = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cake-booking');
    }

    public function book(): void
    {
        try {
            $customerId = $this->customerId;

            if ($customerId === '' && trim($this->newName) !== '') {
                $customerId = (string) CreateCustomer::handle(trim($this->newName), trim($this->newPhone) ?: null)->id;
            }

            CakeOrders::book(Auth::user()->shop, [
                'customer_id' => $customerId, 'size' => $this->size, 'flavour' => $this->flavour, 'message' => $this->message, 'design_note' => $this->designNote,
                'pickup_at' => $this->pickupAt, 'price' => $this->price, 'deposit' => $this->deposit,
                'payment_method' => is_numeric($this->depositMethod) ? 'account' : 'cash', 'shop_account_id' => is_numeric($this->depositMethod) ? (int) $this->depositMethod : null,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'cake-booking');
        $this->toastSuccess('Cake order booked.');
    }

    public function markReady(int $id): void
    {
        CakeOrders::markReady(CakeOrder::findOrFail($id));
    }

    public function startCollect(int $id): void
    {
        $this->collectingId = $id;
        $this->collectMethod = 'cash';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cake-collect');
    }

    public function collect(): void
    {
        try {
            $sale = CakeOrders::collect(CakeOrder::findOrFail((int) $this->collectingId), $this->collectMethod === 'unpaid' ? null : (is_numeric($this->collectMethod) ? 'account' : 'cash'), is_numeric($this->collectMethod) ? (int) $this->collectMethod : null, null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'cake-collect');
        $this->toastSuccess('Collected and billed as '.$sale->invoiceNumber().'.');
    }

    public function cancelOrder(int $id): void
    {
        CakeOrders::cancel(CakeOrder::findOrFail($id), 'Cancelled at the counter');
        $this->toastSuccess('Cancelled. Any advance stays with the customer as a deposit: refund it from their page.');
    }

    public function with(): array
    {
        $open = [CakeOrderStatus::Booked->value, CakeOrderStatus::Ready->value];

        return [
            'orders' => CakeOrder::query()->with(['customer', 'deposit', 'sale'])
                ->when($this->show === 'open', fn ($q) => $q->whereIn('status', $open)->orderBy('pickup_at'), fn ($q) => $q->whereNotIn('status', $open)->latest('pickup_at')->limit(100))
                ->get(),
            'customers' => Customer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'phone']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'collecting' => $this->collectingId ? CakeOrder::with('deposit')->find($this->collectingId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Cakes ordered ahead, with the advance taken and when they're collected">Cake Orders</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'To make & collect', 'done' => 'Collected & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openBooking" data-book-cake>Book a Cake</x-ui.button>
    </div>

    @if ($orders->isEmpty())
        <x-ui.empty-state title="No cake orders here" description="Book one with its size, flavour, message, pickup time and advance." />
    @else
        <x-ui.table :headers="['Order', 'Customer', 'Cake', 'Pickup', 'Price', 'Advance', '']" data-cake-orders>
            @foreach ($orders as $order)
                <tr wire:key="cake-{{ $order->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $order->reference() }}<span class="block text-xs font-normal text-ink-faint">{{ $order->status->label() }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->customer?->name }}<span class="block text-xs">{{ $order->customer?->phone }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $order->size }} · {{ $order->flavour }}
                        @if ($order->message)
                            <span class="block text-xs text-ink-muted">“{{ $order->message }}”</span>
                        @endif
                        @if ($order->design_note)
                            <span class="block text-xs text-ink-faint">{{ $order->design_note }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->pickup_at->format('d M, g:i a') }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format((float) $order->price, 0) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->deposit ? 'Rs '.number_format((float) $order->deposit->amount, 0) : '—' }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        @if ($order->status === \App\Enums\CakeOrderStatus::Booked)
                            <x-ui.button size="sm" variant="ghost" wire:click="markReady({{ $order->id }})">Ready</x-ui.button>
                        @endif
                        @if ($order->status->isOpen())
                            <x-ui.button size="sm" wire:click="startCollect({{ $order->id }})" data-collect="{{ $order->id }}">Collect</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="cancelOrder({{ $order->id }})" confirm="Cancel {{ $order->reference() }}?">Cancel</x-ui.button>
                        @elseif ($order->sale)
                            <a href="{{ route('food-orders.receipt', $order->sale) }}" target="_blank" class="text-xs font-semibold text-link">Receipt</a>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="cake-booking" max-width="lg">
        <form wire:submit="book" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Book a cake</h2>
            <x-ui.field label="Customer" name="customerId" for="cakeCustomer">
                <select wire:model.live="customerId" id="cakeCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">New customer…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($customerId === '')
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Name" name="newName" for="cakeNewName"><x-ui.input wire:model="newName" id="cakeNewName" /></x-ui.field>
                    <x-ui.field label="Mobile" name="newPhone" for="cakeNewPhone"><x-ui.input wire:model="newPhone" id="cakeNewPhone" inputmode="tel" /></x-ui.field>
                </div>
            @endif
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Size" name="size" for="cakeSize"><x-ui.input wire:model="size" id="cakeSize" placeholder="2 pound" /></x-ui.field>
                <x-ui.field label="Flavour" name="flavour" for="cakeFlavour"><x-ui.input wire:model="flavour" id="cakeFlavour" placeholder="Chocolate fudge" /></x-ui.field>
                <x-ui.field label="Message on the cake" name="message" for="cakeMessage" help="Optional"><x-ui.input wire:model="message" id="cakeMessage" placeholder="Happy Birthday Ayesha" /></x-ui.field>
                <x-ui.field label="Pickup" name="pickupAt" for="cakePickup"><x-ui.input wire:model="pickupAt" id="cakePickup" type="datetime-local" /></x-ui.field>
            </div>
            <x-ui.field label="Design notes" name="designNote" for="cakeDesign" help="Optional"><x-ui.input wire:model="designNote" id="cakeDesign" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field label="Price (Rs)" name="price" for="cakePrice"><x-ui.input wire:model="price" id="cakePrice" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Advance (Rs)" name="deposit" for="cakeDeposit" help="Optional"><x-ui.input wire:model="deposit" id="cakeDeposit" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Advance paid by" name="depositMethod" for="cakeDepositMethod">
                    <select wire:model="depositMethod" id="cakeDepositMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cake-booking' })">Cancel</x-ui.button><x-ui.button type="submit">Book</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cake-collect" max-width="sm">
        <form wire:submit="collect" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Collect {{ $collecting?->reference() }}</h2>
            @if ($collecting)
                <p class="text-sm text-ink-muted">Price Rs {{ number_format((float) $collecting->price, 0) }}{{ $collecting->depositLeft() > 0 ? '; the advance of Rs '.number_format($collecting->depositLeft(), 0).' pays part of it' : '' }}. Any sales tax you charge is added on the bill.</p>
            @endif
            <x-ui.field label="The rest is paid by" name="collectMethod" for="collectMethod">
                <select wire:model="collectMethod" id="collectMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="cash">Cash</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">Card / wallet: {{ $account->name }}</option>
                    @endforeach
                    <option value="unpaid">On their account</option>
                </select>
            </x-ui.field>
            <x-ui.error :messages="$errors->get('amountPaid')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cake-collect' })">Cancel</x-ui.button><x-ui.button type="submit">Collect & bill</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
