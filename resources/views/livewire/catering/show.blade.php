<?php

use App\Actions\CateringEvents;
use App\Enums\CateringItemKind;
use App\Enums\CateringStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CateringEvent;
use App\Models\CateringOption;
use App\Models\MenuItem;
use App\Models\Product;
use App\Models\ShopAccount;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One catering event (Food group P2): its quote options (per head, dishes,
 * extras), the quote as a PDF and a WhatsApp message, confirming with an
 * option, a guaranteed headcount and a deposit, the prep list, the bill on
 * the final headcount (the deposit first, the rest now, on instalments or on
 * account), and cancelling (the deposit kept within the shop's cutoff).
 */
new #[Layout('layouts.app')] #[Title('Catering Event')] class extends Component
{
    use Toasts;

    #[Locked]
    public int $eventId;

    public ?int $optionId = null;
    public string $optionName = '';
    public string $perHead = '';
    /** @var list<array{kind: string, menu_item_id: string, name: string, portions_per_head: string, amount: string}> */
    public array $optionItems = [];

    public string $chosenOption = '';
    public string $guaranteed = '';
    public string $deposit = '';
    public string $depositMethod = 'cash';

    public string $finalGuests = '';
    public string $discount = '';
    public string $payMethod = 'cash';
    public string $amountPaid = '';
    public string $instalments = '0';
    public string $firstDue = '';

    public string $cancelReason = '';

    public function mount(CateringEvent $event): void
    {
        $this->eventId = $event->id;
        $this->guaranteed = (string) $event->guests_expected;
    }

    protected function event(): CateringEvent
    {
        return CateringEvent::with(['customer', 'options.items', 'chosenOption.items', 'sale'])->findOrFail($this->eventId);
    }

    public function editOption(?int $id = null): void
    {
        $option = $id ? CateringOption::with('items')->findOrFail($id) : null;
        $this->optionId = $option?->id;
        $this->optionName = (string) $option?->name;
        $this->perHead = $option ? (string) (0 + $option->per_head_price) : '';
        $this->optionItems = $option ? $option->items->map(fn ($i) => ['kind' => $i->kind->value, 'menu_item_id' => (string) ($i->menu_item_id ?? ''), 'name' => $i->name, 'portions_per_head' => (string) (0 + ($i->portions_per_head ?? 1)), 'amount' => (string) (0 + ($i->amount ?? 0))])->all() : [];
        $this->addDish();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'catering-option');
    }

    public function addDish(): void
    {
        $this->optionItems[] = ['kind' => 'dish', 'menu_item_id' => '', 'name' => '', 'portions_per_head' => '1', 'amount' => ''];
    }

    public function addExtra(): void
    {
        $this->optionItems[] = ['kind' => 'extra', 'menu_item_id' => '', 'name' => '', 'portions_per_head' => '', 'amount' => ''];
    }

    public function saveOption(): void
    {
        try {
            CateringEvents::saveOption($this->event(), $this->optionName, $this->perHead, $this->optionItems, $this->optionId ? CateringOption::findOrFail($this->optionId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'catering-option');
        $this->toastSuccess('Option saved.');
    }

    public function removeOption(int $id): void
    {
        $this->attempt(fn () => CateringEvents::removeOption(CateringOption::findOrFail($id)), 'Option removed.');
    }

    public function markQuoted(): void
    {
        $this->attempt(fn () => CateringEvents::markQuoted($this->event()), 'Marked as quoted.');
    }

    public function confirm(): void
    {
        $this->attempt(fn () => CateringEvents::confirm($this->event(), (int) $this->chosenOption, (int) $this->guaranteed, (float) ($this->deposit ?: 0), is_numeric($this->depositMethod) ? 'account' : 'cash', is_numeric($this->depositMethod) ? (int) $this->depositMethod : null, Auth::id()), 'Confirmed.', 'catering-confirm');
    }

    public function addDeposit(): void
    {
        $this->attempt(fn () => CateringEvents::addDeposit($this->event(), (float) $this->deposit, is_numeric($this->depositMethod) ? 'account' : 'cash', is_numeric($this->depositMethod) ? (int) $this->depositMethod : null, Auth::id()), 'Deposit received.', 'catering-deposit');
    }

    public function bill(): void
    {
        $event = $this->event();
        $method = $this->payMethod === 'unpaid' ? null : (is_numeric($this->payMethod) ? 'account' : 'cash');
        $account = is_numeric($this->payMethod) ? (int) $this->payMethod : null;
        $final = filled($this->finalGuests) ? (int) $this->finalGuests : null;

        try {
            $figures = CateringEvents::preview($event, $final, (float) ($this->discount ?: 0), $method, $account);
            $paid = $method === null ? 0.0 : (filled($this->amountPaid) ? (float) $this->amountPaid : $figures['balance']);
            $plan = [];
            $count = max(0, min(12, (int) $this->instalments));

            if ($count > 0) {
                $rest = round($figures['balance'] - $paid, 2);
                $each = floor($rest / $count * 100) / 100;
                $start = filled($this->firstDue) ? \Carbon\Carbon::parse($this->firstDue) : now()->addMonth();

                for ($i = 0; $i < $count; $i++) {
                    $plan[] = ['due_date' => $start->copy()->addMonths($i)->toDateString(), 'amount' => $i === $count - 1 ? round($rest - $each * ($count - 1), 2) : $each];
                }
            }

            $sale = CateringEvents::bill($event, $final, (float) ($this->discount ?: 0), $paid, $method, $account, $plan, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'catering-bill');
        $this->toastSuccess('Billed as '.$sale->invoiceNumber().'.');
    }

    public function cancel(): void
    {
        try {
            $kept = CateringEvents::cancel($this->event(), $this->cancelReason);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'catering-cancel');
        $this->toastSuccess($kept ? 'Cancelled. The deposit is kept: it was within the cutoff.' : 'Cancelled. Any deposit stays with the customer, to refund from their page.');
    }

    protected function attempt(callable $action, string $done, ?string $modal = null): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        if ($modal) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($done);
    }

    public function with(): array
    {
        $event = $this->event();
        $method = $this->payMethod === 'unpaid' ? null : (is_numeric($this->payMethod) ? 'account' : 'cash');
        $preview = null;

        if ($event->status === CateringStatus::Confirmed) {
            try {
                $preview = CateringEvents::preview($event, filled($this->finalGuests) ? (int) $this->finalGuests : null, (float) ($this->discount ?: 0), $method, is_numeric($this->payMethod) ? (int) $this->payMethod : null);
            } catch (ValidationException) {
            }
        }

        $needs = CateringEvents::ingredients($event);

        return [
            'event' => $event,
            'quotable' => in_array($event->status, [CateringStatus::Enquiry, CateringStatus::Quoted], true),
            'menu' => MenuItem::query()->where('is_active', true)->where('is_deal', false)->orderBy('name')->get(['id', 'name']),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'deposits' => $event->deposits()->get(),
            'depositsLeft' => $event->depositsLeft(),
            'preview' => $preview,
            'prep' => collect($needs)->map(fn ($qty, $id) => ['product' => Product::find($id), 'quantity' => $qty])->filter(fn ($row) => $row['product'] !== null)->values(),
            'whatsapp' => $event->customer?->phone ? 'https://wa.me/'.ltrim((string) \App\Support\PhoneNumber::normalize($event->customer->phone), '+').'?text='.rawurlencode(CateringEvents::quoteText($event)) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :back="route('catering.index')" back-label="Catering" subtitle="{{ $event->reference() }} · {{ $event->customer?->name }} · {{ $event->event_date->format('D d M Y') }}{{ $event->venue ? ' · '.$event->venue : '' }}">{{ $event->title }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-end gap-2" data-page-actions>
        <x-ui.badge :variant="$event->status === \App\Enums\CateringStatus::Confirmed ? 'success' : 'neutral'" data-status>{{ $event->status->label() }}</x-ui.badge>
        @if ($event->options->isNotEmpty())
            <a href="{{ route('catering.quote', $event) }}" class="ui-btn inline-flex items-center rounded-full border border-line bg-surface px-4 py-2 text-sm font-semibold text-ink shadow-soft" data-quote-pdf>Quote PDF</a>
            @if ($whatsapp)
                <a href="{{ $whatsapp }}" target="_blank" rel="noopener" class="ui-btn inline-flex items-center rounded-full border border-line bg-surface px-4 py-2 text-sm font-semibold text-ink shadow-soft" data-quote-whatsapp>Send on WhatsApp</a>
            @endif
        @endif
        <a href="{{ route('catering.beo', $event) }}"
            class="ui-btn inline-flex items-center rounded-full border border-line bg-surface px-4 py-2 text-sm font-semibold text-ink shadow-soft" data-beo-pdf>Event sheet</a>
        @if ($quotable)
            <x-ui.button variant="secondary" wire:click="markQuoted">Mark as quoted</x-ui.button>
            <x-ui.button x-on:click="$dispatch('open-modal', { name: 'catering-confirm' })" data-confirm-event>Confirm</x-ui.button>
        @elseif ($event->status === \App\Enums\CateringStatus::Confirmed)
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'catering-deposit' })">Add deposit</x-ui.button>
            <x-ui.button x-on:click="$dispatch('open-modal', { name: 'catering-bill' })" data-bill-event>Bill the event</x-ui.button>
        @elseif ($event->sale)
            <a href="{{ route('sales.show', $event->sale) }}" wire:navigate class="text-sm font-semibold text-link">{{ $event->sale->invoiceNumber() }}</a>
        @endif
        @if ($event->status->isOpen())
            <x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'catering-cancel' })">Cancel event</x-ui.button>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-3 lg:col-span-2">
            <div class="flex items-center justify-between"><h2 class="text-base font-bold text-ink">Options</h2>
                @if ($quotable)<x-ui.button size="sm" variant="secondary" wire:click="editOption" data-add-option>Add Option</x-ui.button>@endif
            </div>
            @forelse ($event->options as $option)
                <x-ui.card wire:key="option-{{ $option->id }}" data-option="{{ $option->id }}">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <p class="font-semibold text-ink">{{ $option->name }}{{ $event->chosen_option_id === $option->id ? ' · chosen' : '' }}</p>
                            <p class="text-sm text-ink-muted">Rs {{ number_format((float) $option->per_head_price, 0) }} per head · Rs {{ number_format($option->totalFor($event->guests_expected), 0) }} for {{ $event->guests_expected }}</p>
                        </div>
                        @if ($quotable)
                            <span><x-ui.button size="sm" variant="ghost" wire:click="editOption({{ $option->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="removeOption({{ $option->id }})" confirm="Remove {{ $option->name }}?">Remove</x-ui.button></span>
                        @endif
                    </div>
                    <ul class="mt-2 text-sm text-ink-muted">
                        @foreach ($option->items as $item)
                            <li>{{ $item->name }}{{ $item->kind === \App\Enums\CateringItemKind::Extra ? ' · Rs '.number_format((float) $item->amount, 0) : ((float) $item->portions_per_head != 1.0 ? ' · '.\App\Support\Quantity::plain($item->portions_per_head).' per head' : '') }}</li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @empty
                <x-ui.empty-state title="No options yet" description="Add one or more menus, each with its price per head." />
            @endforelse
        </div>

        <div class="space-y-3">
            <x-ui.card>
                <h2 class="text-base font-bold text-ink">Guests</h2>
                <dl class="mt-2 space-y-1 text-sm">
                    <div class="flex justify-between"><dt class="text-ink-muted">Expected</dt><dd class="text-ink">{{ $event->guests_expected }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-muted">Guaranteed</dt><dd class="text-ink">{{ $event->guests_guaranteed ?? '—' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-muted">Final</dt><dd class="text-ink">{{ $event->guests_final ?? '—' }}</dd></div>
                </dl>
            </x-ui.card>
            <x-ui.card data-deposits>
                <h2 class="text-base font-bold text-ink">Deposits</h2>
                @forelse ($deposits as $d)
                    <p class="mt-1 text-sm text-ink-muted">{{ $d->number() }} · Rs {{ number_format((float) $d->amount, 0) }} on {{ $d->received_on->format('d M') }}</p>
                @empty
                    <p class="mt-1 text-sm text-ink-faint">None yet.</p>
                @endforelse
                <p class="mt-2 text-sm font-semibold text-ink">Held now: Rs {{ number_format($depositsLeft, 0) }}</p>
                <p class="mt-1 text-xs text-ink-faint">Kept if the event is cancelled within {{ (int) $event->shop->catering_forfeit_days }} days of its date.</p>
            </x-ui.card>
            @if ($prep->isNotEmpty())
                <x-ui.card data-prep-list>
                    <h2 class="text-base font-bold text-ink">Prep list</h2>
                    <p class="text-xs text-ink-faint">From the recipes, for {{ $event->billedGuests() }} guests.</p>
                    <ul class="mt-2 text-sm text-ink-muted">
                        @foreach ($prep as $row)
                            <li>{{ $row['product']->name }}: {{ $row['product']->unit->groupedAmount($row['quantity']) ?: \App\Support\Quantity::plain($row['quantity']) }}</li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif
        </div>
    </div>

    <livewire:catering.crew :event="$event" :key="'crew-'.$event->id" />

    <x-ui.modal name="catering-option" max-width="2xl">
        <form wire:submit="saveOption" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $optionId ? 'Edit option' : 'Add an option' }}</h2>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Name" name="optionName" for="optionName"><x-ui.input wire:model="optionName" id="optionName" placeholder="Menu A" /></x-ui.field>
                <x-ui.field label="Price per head (Rs)" name="perHead" for="perHead"><x-ui.input wire:model="perHead" id="perHead" type="number" min="0" step="1" /></x-ui.field>
            </div>
            <div class="space-y-2">
                @foreach ($optionItems as $i => $row)
                    <div class="grid grid-cols-6 gap-2" wire:key="oi-{{ $i }}">
                        @if ($row['kind'] === 'dish')
                            <select wire:model="optionItems.{{ $i }}.menu_item_id" class="col-span-2 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink" aria-label="Menu item">
                                <option value="">Just a name…</option>
                                @foreach ($menu as $m)
                                    <option value="{{ $m->id }}">{{ $m->name }}</option>
                                @endforeach
                            </select>
                            <x-ui.input wire:model="optionItems.{{ $i }}.name" class="col-span-3" aria-label="Dish" placeholder="Dish (or from the menu)" />
                            <x-ui.input wire:model="optionItems.{{ $i }}.portions_per_head" type="number" min="0" step="0.001" aria-label="Portions per head" />
                        @else
                            <x-ui.input wire:model="optionItems.{{ $i }}.name" class="col-span-4" aria-label="Extra" placeholder="Tent, crockery, staff" />
                            <x-ui.input wire:model="optionItems.{{ $i }}.amount" class="col-span-2" type="number" min="0" step="1" aria-label="Amount (Rs)" />
                        @endif
                    </div>
                @endforeach
                <x-ui.error :messages="collect($errors->getMessages())->filter(fn ($m, $k) => str_starts_with($k, 'optionItems'))->flatten()->all()" />
                <div class="flex gap-2"><x-ui.button size="sm" variant="ghost" wire:click="addDish">Add a dish</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="addExtra">Add an extra</x-ui.button></div>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-option' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="catering-confirm" max-width="md">
        <form wire:submit="confirm" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Confirm the event</h2>
            <x-ui.field label="Option chosen" name="optionId" for="chosenOption">
                <select wire:model="chosenOption" id="chosenOption" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                    <option value="">Choose…</option>
                    @foreach ($event->options as $option)
                        <option value="{{ $option->id }}">{{ $option->name }} · Rs {{ number_format((float) $option->per_head_price, 0) }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Guaranteed guests" name="guaranteed" for="guaranteed" help="The bill is never for fewer."><x-ui.input wire:model="guaranteed" id="guaranteed" type="number" min="1" /></x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Deposit (Rs)" name="depositAmount" for="confirmDeposit"><x-ui.input wire:model="deposit" id="confirmDeposit" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Paid by" name="depositMethod" for="confirmDepositMethod">
                    <select wire:model="depositMethod" id="confirmDepositMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach
                    </select>
                </x-ui.field>
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-confirm' })">Cancel</x-ui.button><x-ui.button type="submit">Confirm</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="catering-deposit" max-width="sm">
        <form wire:submit="addDeposit" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Add a deposit</h2>
            <x-ui.field label="Amount (Rs)" name="depositAmount" for="moreDeposit"><x-ui.input wire:model="deposit" id="moreDeposit" type="number" min="1" step="1" /></x-ui.field>
            <x-ui.field label="Paid by" name="depositMethod" for="moreDepositMethod">
                <select wire:model="depositMethod" id="moreDepositMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                    <option value="cash">Cash</option>
                    @foreach ($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach
                </select>
            </x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-deposit' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="catering-bill" max-width="lg">
        <form wire:submit="bill" class="space-y-4 p-6" data-bill-form>
            <h2 class="text-lg font-bold text-ink">Bill the event</h2>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Final guests" name="finalGuests" for="finalGuests" help="Never below the guaranteed {{ $event->guests_guaranteed }}."><x-ui.input wire:model.live.debounce.400ms="finalGuests" id="finalGuests" type="number" min="1" /></x-ui.field>
                <x-ui.field label="Discount (Rs)" name="discount" for="eventDiscount"><x-ui.input wire:model.live.debounce.400ms="discount" id="eventDiscount" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="The rest is paid by" name="payMethod" for="eventPayMethod">
                    <select wire:model.live="payMethod" id="eventPayMethod" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                        <option value="cash">Cash</option>
                        @foreach ($accounts as $a)<option value="{{ $a->id }}">Card / bank: {{ $a->name }}</option>@endforeach
                        <option value="unpaid">Nothing now (on account or instalments)</option>
                    </select>
                </x-ui.field>
                <x-ui.field label="Paid now (Rs)" name="amountPaid" for="eventPaid" help="Blank: all of the rest."><x-ui.input wire:model="amountPaid" id="eventPaid" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Instalments for the rest" name="installmentCount" for="eventInstalments" help="0: no plan"><x-ui.input wire:model="instalments" id="eventInstalments" type="number" min="0" max="12" /></x-ui.field>
                <x-ui.field label="First due" name="firstDue" for="eventFirstDue" help="Then monthly"><x-ui.input wire:model="firstDue" id="eventFirstDue" type="date" /></x-ui.field>
            </div>
            @if ($preview)
                <dl class="space-y-0.5 text-sm" data-bill-preview>
                    <div class="flex justify-between text-ink-muted"><dt>{{ $preview['guests'] }} guests + extras</dt><dd>Rs {{ number_format($preview['items'], 2) }}</dd></div>
                    @if ($preview['discount'] > 0)<div class="flex justify-between text-ink-muted"><dt>Discount</dt><dd>− Rs {{ number_format($preview['discount'], 2) }}</dd></div>@endif
                    @if ($preview['service_charge'] > 0)<div class="flex justify-between text-ink-muted"><dt>Service charge</dt><dd>Rs {{ number_format($preview['service_charge'], 2) }}</dd></div>@endif
                    @if ($preview['tax_amount'] > 0)<div class="flex justify-between text-ink-muted"><dt>Sales tax (your rate)</dt><dd>Rs {{ number_format($preview['tax_amount'], 2) }}</dd></div>@endif
                    <div class="flex justify-between font-bold text-ink"><dt>Total</dt><dd>Rs {{ number_format($preview['total'], 2) }}</dd></div>
                    <div class="flex justify-between text-ink-muted"><dt>From deposits</dt><dd>− Rs {{ number_format($preview['deposits'], 2) }}</dd></div>
                    <div class="flex justify-between font-semibold text-ink"><dt>Left to pay</dt><dd>Rs {{ number_format($preview['balance'], 2) }}</dd></div>
                </dl>
            @endif
            <x-ui.error :messages="array_merge($errors->get('amountPaid'), $errors->get('installmentCount'))" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-bill' })">Cancel</x-ui.button><x-ui.button type="submit">Bill</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="catering-cancel" max-width="sm">
        <form wire:submit="cancel" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Cancel the event</h2>
            <p class="text-sm text-ink-muted">Within {{ (int) $event->shop->catering_forfeit_days }} days of a confirmed event, the deposit is kept. Earlier, it stays the customer's to refund.</p>
            <x-ui.field label="Why" name="cancelReason" for="eventCancelReason"><x-ui.input wire:model="cancelReason" id="eventCancelReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-cancel' })">Keep it</x-ui.button><x-ui.button type="submit" variant="danger">Cancel event</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
