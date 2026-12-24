<?php

use App\Actions\CreateCustomer;
use App\Actions\Layaways;
use App\Enums\LayawayStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Layaway;
use App\Models\Product;
use App\Models\ShopAccount;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Layaway (clothing shops, App\Actions\Layaways): items put aside for a
 * customer against a deposit, picked up and paid for later. The list, and
 * the form that puts items aside; each one is managed on its own page.
 */
new #[Layout('layouts.app')] #[Title('Layaway')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    public string $customerId = '';
    public string $newName = '';
    public string $newPhone = '';
    public string $search = '';
    /** @var list<array{product_id: int, name: string, quantity: string, unit_price: string}> */
    public array $lines = [];
    public string $holdUntil = '';
    public string $note = '';
    public string $deposit = '';
    public string $depositMethod = 'cash';

    public function openForm(): void
    {
        $this->reset('customerId', 'newName', 'newPhone', 'search', 'lines', 'holdUntil', 'note', 'deposit');
        $this->depositMethod = 'cash';
        $this->holdUntil = now()->addDays(30)->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'layaway-form');
    }

    public function addProduct(int $productId): void
    {
        $product = Product::findOrFail($productId);

        foreach ($this->lines as $i => $line) {
            if ($line['product_id'] === $product->id) {
                $this->lines[$i]['quantity'] = (string) Quantity::add($line['quantity'], 1);
                $this->search = '';

                return;
            }
        }

        $this->lines[] = ['product_id' => $product->id, 'name' => $product->name, 'quantity' => '1', 'unit_price' => (string) (0 + $product->price)];
        $this->search = '';
    }

    public function removeLine(int $i): void
    {
        unset($this->lines[$i]);
        $this->lines = array_values($this->lines);
    }

    public function save(): void
    {
        $this->validate([
            'newName' => [$this->customerId === '' ? 'required' : 'nullable', 'string', 'max:100'],
            'newPhone' => ['nullable', 'string', 'max:20'],
            'holdUntil' => ['nullable', 'date'],
            'deposit' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ], [], ['newName' => 'customer\'s name', 'holdUntil' => 'hold until']);

        try {
            $customer = $this->customerId !== ''
                ? Customer::findOrFail((int) $this->customerId)
                : CreateCustomer::handle(trim($this->newName), trim($this->newPhone) ?: null);

            $layaway = Layaways::create(
                customer: $customer,
                lines: $this->lines,
                holdUntil: $this->holdUntil ?: null,
                note: $this->note,
                deposit: (float) ($this->deposit ?: 0),
                method: is_numeric($this->depositMethod) ? 'account' : 'cash',
                shopAccountId: is_numeric($this->depositMethod) ? (int) $this->depositMethod : null,
                userId: Auth::id(),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'layaway-form');
        $this->toastSuccess($layaway->reference().' put aside.');
        $this->redirectRoute('layaways.show', $layaway, navigate: true);
    }

    public function with(): array
    {
        $term = trim($this->search);

        return [
            'layaways' => Layaway::query()->with(['customer', 'lines', 'deposits'])
                ->when(
                    $this->show === 'open',
                    fn ($q) => $q->where('status', LayawayStatus::Open->value)->orderByRaw('hold_until IS NULL')->orderBy('hold_until'),
                    fn ($q) => $q->where('status', '!=', LayawayStatus::Open->value)->latest('id')->limit(100),
                )
                ->get(),
            'matches' => $term === '' ? collect() : Product::query()
                ->whereNull('archived_at')
                ->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('barcode', $term))
                ->orderBy('name')->limit(8)->get(['id', 'name', 'price', 'stock_quantity', 'unit']),
            'customers' => Customer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'phone']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'formTotal' => round(collect($this->lines)->sum(fn (array $line) => Quantity::money(
                is_numeric($line['unit_price']) ? $line['unit_price'] : 0,
                is_numeric($line['quantity']) ? $line['quantity'] : 0,
            )), 2),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Items put aside for a customer against a deposit, picked up and paid for later">Layaway</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Held', 'done' => 'Picked up & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openForm" data-new-layaway>Put Items Aside</x-ui.button>
    </div>

    @if ($layaways->isEmpty())
        <x-ui.empty-state title="Nothing on layaway here" description="Put items aside for a customer with a deposit; they stay in stock but can't be sold to anyone else." />
    @else
        <x-ui.table :headers="['Layaway', 'Customer', 'Items', 'Hold until', 'Total', 'Deposited', '']" data-layaways>
            @foreach ($layaways as $layaway)
                <tr wire:key="layaway-{{ $layaway->id }}" data-layaway="{{ $layaway->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">
                        {{ $layaway->reference() }}
                        <span class="mt-0.5 block"><x-ui.badge :variant="$layaway->status->badge()">{{ $layaway->status->label() }}</x-ui.badge></span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $layaway->customer?->name }}<span class="block text-xs">{{ $layaway->customer?->phone }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $layaway->lines->map(fn ($line) => $line->product_name.' × '.Quantity::normalize($line->quantity))->implode(', ') }}</td>
                    <td @class(['px-4 py-2.5 text-sm', 'font-semibold text-danger' => $layaway->isOverdue(), 'text-ink-muted' => ! $layaway->isOverdue()])>
                        {{ $layaway->hold_until?->format('d M Y') ?? '—' }}
                    </td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink">Rs {{ number_format($layaway->total(), 0) }}</td>
                    <td class="px-4 py-2.5 text-sm tabular-nums text-ink-muted">Rs {{ number_format($layaway->deposited(), 0) }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        <x-ui.button size="sm" variant="secondary" href="{{ route('layaways.show', $layaway) }}" wire:navigate>Open</x-ui.button>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="layaway-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Put items aside</h2>
            <x-ui.field label="Customer" name="customerId" for="layawayCustomer">
                <select wire:model.live="customerId" id="layawayCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">New customer…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($customerId === '')
                <div class="grid grid-cols-2 gap-3">
                    <x-ui.field label="Name" name="newName" for="layawayNewName"><x-ui.input wire:model="newName" id="layawayNewName" /></x-ui.field>
                    <x-ui.field label="Mobile" name="newPhone" for="layawayNewPhone"><x-ui.input wire:model="newPhone" id="layawayNewPhone" inputmode="tel" /></x-ui.field>
                </div>
            @endif

            <div>
                <x-ui.field label="Add an item" name="lines" for="layawaySearch">
                    <x-ui.input wire:model.live.debounce.300ms="search" id="layawaySearch" placeholder="Name or barcode" autocomplete="off" />
                </x-ui.field>
                @if ($matches->isNotEmpty())
                    <ul class="mt-1 divide-y divide-line rounded-lg border border-line" data-layaway-matches>
                        @foreach ($matches as $match)
                            <li wire:key="match-{{ $match->id }}">
                                <button type="button" wire:click="addProduct({{ $match->id }})"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-surface-sunken">
                                    <span class="text-ink">{{ $match->name }}</span>
                                    <span class="text-xs text-ink-faint">Rs {{ number_format((float) $match->price, 0) }} · {{ $match->unit->amount($match->stock_quantity) }} in stock</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            @if ($lines !== [])
                <div class="space-y-2" data-layaway-lines>
                    @foreach ($lines as $i => $line)
                        <div wire:key="layaway-line-{{ $line['product_id'] }}" class="grid grid-cols-12 items-end gap-2">
                            <p class="col-span-12 text-sm font-medium text-ink sm:col-span-5">{{ $line['name'] }}</p>
                            <x-ui.field label="Qty" name="lines.{{ $i }}.quantity" for="layawayQty{{ $i }}" class="col-span-4 sm:col-span-2">
                                <x-ui.input wire:model.live.debounce.400ms="lines.{{ $i }}.quantity" id="layawayQty{{ $i }}" inputmode="decimal" />
                            </x-ui.field>
                            <x-ui.field label="Price (Rs)" name="lines.{{ $i }}.unit_price" for="layawayPrice{{ $i }}" class="col-span-6 sm:col-span-4">
                                <x-ui.input wire:model.live.debounce.400ms="lines.{{ $i }}.unit_price" id="layawayPrice{{ $i }}" type="number" min="0" step="1" />
                            </x-ui.field>
                            <div class="col-span-2 sm:col-span-1">
                                <x-ui.button size="sm" variant="danger-ghost" wire:click="removeLine({{ $i }})" aria-label="Remove {{ $line['name'] }}">✕</x-ui.button>
                            </div>
                        </div>
                    @endforeach
                    <p class="text-right text-sm font-semibold text-ink" data-layaway-total>Total Rs {{ number_format($formTotal, 0) }}</p>
                </div>
            @endif

            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field label="Hold until" name="holdUntil" for="layawayHoldUntil" help="Optional"><x-ui.input wire:model="holdUntil" id="layawayHoldUntil" type="date" /></x-ui.field>
                <x-ui.field label="Deposit now (Rs)" name="deposit" for="layawayDeposit" help="Optional">
                    <x-ui.input wire:model="deposit" id="layawayDeposit" type="number" min="0" step="1" />
                </x-ui.field>
                <x-ui.field label="Deposit paid by" name="depositMethod" for="layawayDepositMethod">
                    <select wire:model="depositMethod" id="layawayDepositMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
            <x-ui.field label="Note" name="note" for="layawayNote" help="Optional"><x-ui.input wire:model="note" id="layawayNote" /></x-ui.field>
            <x-ui.error :messages="$errors->get('depositAmount')" />
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'layaway-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Put aside</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
