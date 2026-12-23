<?php

use App\Actions\FoodOrders;
use App\Enums\FoodItemStatus;
use App\Enums\FoodOrderStatus;
use App\Enums\FoodOrderType;
use App\Livewire\Concerns\BillsFoodOrder;
use App\Livewire\Concerns\SplitsFoodBillEqually;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\FoodOrder;
use App\Models\FoodOrderItem;
use App\Models\MenuCategory;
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
 * One food order (Food group P1): the menu to add from (with a dialog for
 * an item's sizes and add-ons), products sold as they are, the lines and
 * their kitchen status, Send to Kitchen (a ticket per station, printed from
 * the browser), voids, the order's details, and the bill (BillsFoodOrder;
 * split equally, SplitsFoodBillEqually).
 *
 * Guards: the route needs food-orders; voiding a line the kitchen already
 * has, or cancelling an order with such lines, needs sales-edit-cancel.
 */
new #[Layout('layouts.app')] #[Title('Food Order')] class extends Component
{
    use BillsFoodOrder, SplitsFoodBillEqually, Toasts;

    #[Locked]
    public int $orderId;

    public string $category = '';
    public string $productSearch = '';

    // The add-ons dialog.
    public ?int $pickingId = null;
    /** @var array<int|string, list<string>|string> group id => chosen option id(s) */
    public array $picked = [];
    public int $pickQuantity = 1;
    public string $pickNote = '';

    // Void and cancel.
    public ?int $voidingId = null;
    public string $voidReason = '';
    public string $cancelReason = '';

    // Details.
    public string $waiterId = '';
    public string $customerId = '';
    public string $guests = '';
    public string $note = '';
    public string $deliveryName = '';
    public string $deliveryPhone = '';
    public string $deliveryAddress = '';
    public string $deliveryCharge = '';
    public string $moveTo = '';

    public ?int $sentKot = null;

    public function mount(FoodOrder $order): void
    {
        $this->orderId = $order->id;
        $this->fillDetails($order);
    }

    protected function order(): FoodOrder
    {
        return FoodOrder::with(['items', 'diningTable', 'waiter', 'customer'])->findOrFail($this->orderId);
    }

    protected function fillDetails(FoodOrder $order): void
    {
        $this->waiterId = (string) ($order->waiter_id ?? '');
        $this->customerId = (string) ($order->customer_id ?? '');
        $this->guests = (string) ($order->guests ?? '');
        $this->note = (string) $order->note;
        $this->deliveryName = (string) $order->delivery_name;
        $this->deliveryPhone = (string) $order->delivery_phone;
        $this->deliveryAddress = (string) $order->delivery_address;
        $this->deliveryCharge = $order->delivery_charge > 0 ? (string) (0 + $order->delivery_charge) : '';
    }

    public function pick(int $menuItemId): void
    {
        $item = MenuItem::with('modifierGroups.options')->findOrFail($menuItemId);

        if ($item->modifierGroups->isEmpty()) {
            $this->addItem($item->id, 1, [], null);

            return;
        }

        $this->pickingId = $item->id;
        $this->picked = $item->modifierGroups->mapWithKeys(fn ($group) => [$group->id => $group->max_choices === 1 ? (string) ($group->min_choices > 0 ? $group->options->first()?->id : '') : []])->all();
        $this->pickQuantity = 1;
        $this->pickNote = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'pick-options');
    }

    public function addPicked(): void
    {
        $options = collect($this->picked)->flatMap(fn ($value) => (array) $value)->filter(fn ($id) => filled($id))->map(fn ($id) => (int) $id)->values()->all();

        if ($this->addItem((int) $this->pickingId, $this->pickQuantity, $options, $this->pickNote)) {
            $this->dispatch('close-modal', name: 'pick-options');
        }
    }

    protected function addItem(int $menuItemId, int $quantity, array $options, ?string $note): bool
    {
        try {
            FoodOrders::addMenuItem($this->order(), $menuItemId, $quantity, $options, $note);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return false;
        }

        return true;
    }

    public function addProduct(int $productId): void
    {
        try {
            FoodOrders::addProduct($this->order(), $productId, 1);
            $this->productSearch = '';
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function changeQuantity(int $lineId, int $by): void
    {
        $line = FoodOrderItem::where('food_order_id', $this->orderId)->findOrFail($lineId);

        try {
            $line->quantity + $by < 1 ? FoodOrders::remove($line) : FoodOrders::setQuantity($line, (int) $line->quantity + $by);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function approveGuests(): void
    {
        try {
            $kot = FoodOrders::approveGuestItems($this->order());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($kot ? 'Approved and sent to the kitchen on ticket '.$kot.'.' : 'Approved.');
    }

    public function declineGuest(int $lineId): void
    {
        FoodOrders::declineGuestItem(FoodOrderItem::where('food_order_id', $this->orderId)->findOrFail($lineId));
        $this->toastSuccess('Taken off.');
    }

    public function send(): void
    {
        try {
            $this->sentKot = FoodOrders::send($this->order());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->sentKot === null ? $this->toastError('Nothing new to send.') : $this->toastSuccess('Sent to the kitchen on ticket '.$this->sentKot.'.');
    }

    public function askVoid(int $lineId): void
    {
        $line = FoodOrderItem::where('food_order_id', $this->orderId)->findOrFail($lineId);

        if ($line->status === FoodItemStatus::New) {
            FoodOrders::remove($line);

            return;
        }

        abort_unless(Auth::user()->hasAccessTo('sales-edit-cancel'), 403);
        $this->voidingId = $line->id;
        $this->voidReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'void-line');
    }

    public function confirmVoid(): void
    {
        abort_unless(Auth::user()->hasAccessTo('sales-edit-cancel'), 403);

        try {
            FoodOrders::void(FoodOrderItem::where('food_order_id', $this->orderId)->findOrFail((int) $this->voidingId), $this->voidReason, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'void-line');
        $this->toastSuccess('Voided.');
    }

    public function saveDetails(): void
    {
        try {
            FoodOrders::update($this->order(), [
                'waiter_id' => $this->waiterId, 'customer_id' => $this->customerId, 'guests' => $this->guests, 'note' => $this->note,
                'delivery_name' => $this->deliveryName, 'delivery_phone' => $this->deliveryPhone, 'delivery_address' => $this->deliveryAddress, 'delivery_charge' => $this->deliveryCharge,
            ]);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'order-details');
        $this->toastSuccess('Saved.');
    }

    public function moveTable(): void
    {
        try {
            FoodOrders::moveTable($this->order(), (int) $this->moveTo);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'move-table');
        $this->toastSuccess('Moved.');
    }

    public function cancelOrder(): void
    {
        $order = $this->order();
        $sent = $order->items->contains(fn ($line) => in_array($line->status, [FoodItemStatus::Sent, FoodItemStatus::Ready], true) && $line->menu_item_id !== null);
        abort_if($sent && ! Auth::user()->hasAccessTo('sales-edit-cancel'), 403);

        try {
            FoodOrders::cancel($order, $this->cancelReason, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->redirectRoute('food-orders.index', navigate: true);
    }

    public function with(): array
    {
        $order = $this->order();
        $shop = Auth::user()->shop;
        $categories = MenuCategory::query()->orderBy('sort_order')->orderBy('name')->get();
        $menu = MenuItem::query()->where('is_active', true)
            ->when($this->category !== '', fn ($q) => $this->category === 'none' ? $q->whereNull('menu_category_id') : $q->where('menu_category_id', (int) $this->category))
            ->orderBy('sort_order')->orderBy('name')->get();

        return [
            'order' => $order,
            'open' => $order->status === FoodOrderStatus::Open,
            'categories' => $categories,
            'menu' => $menu,
            'products' => strlen(trim($this->productSearch)) >= 2 ? \App\Support\BranchStock::whereHeld(Product::query(), \App\Support\BranchStock::pool((int) $order->shop_id, $order->branch_id !== null ? (int) $order->branch_id : null))->where('name', 'like', '%'.trim($this->productSearch).'%')->orderBy('name')->limit(8)->get() : collect(),
            'picking' => $this->pickingId ? MenuItem::with('modifierGroups.options')->find($this->pickingId) : null,
            'staff' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'customers' => Customer::query()->orderBy('name')->limit(300)->get(['id', 'name', 'phone']),
            'freeTables' => $order->order_type === FoodOrderType::DineIn ? DiningTable::query()->where('is_active', true)->orderBy('name')->get()->reject(fn ($t) => $t->id === $order->dining_table_id) : collect(),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'previews' => $this->shares !== [] && $this->billedSaleIds === [] && $this->equal === null ? $this->sharePreviews($order) : [],
            'equalFigures' => $this->billedSaleIds === [] ? $this->equalPreview($order) : null,
            'canVoid' => Auth::user()->hasAccessTo('sales-edit-cancel'),
            'tipsOn' => (bool) $shop->food_tips_enabled,
            'stations' => $order->items->where('kot_number', '!=', null)->groupBy(fn ($line) => $line->kot_number),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :back="route('food-orders.index')" back-label="Food Orders" subtitle="{{ $order->order_type->label() }}{{ $order->waiter ? ' · taken by '.$order->waiter->name : '' }}{{ $order->guests ? ' · '.$order->guests.' guests' : '' }}">{{ $order->label() }}</x-ui.page-header>
    </x-slot>

    @if ($open)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'order-details' })" data-order-details>Details</x-ui.button>
            @if ($order->order_type === \App\Enums\FoodOrderType::DineIn)
                <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'move-table' })">Move table</x-ui.button>
            @endif
            <x-ui.button variant="secondary" wire:click="send" data-send-kitchen>Send to Kitchen{{ $order->unsentCount() > 0 ? ' ('.$order->unsentCount().')' : '' }}</x-ui.button>
            <x-ui.button wire:click="openBill" data-open-bill>Bill</x-ui.button>
        </div>
    @else
        <x-ui.alert class="mb-4">This order is {{ mb_strtolower($order->status->label()) }}.
            @foreach ($order->sales as $sale)
                <a href="{{ route('food-orders.receipt', $sale) }}" target="_blank" class="font-semibold text-link hover:underline">Receipt {{ $sale->invoiceNumber() }}</a>
            @endforeach
        </x-ui.alert>
    @endif

    @if ($open && $order->pendingCount() > 0)
        <x-ui.alert variant="warning" class="mb-4" data-guest-pending>
            {{ $order->pendingCount() }} {{ str('item')->plural($order->pendingCount()) }} ordered from the table's QR code, waiting for you.
            <span class="ml-2 inline-flex gap-2"><x-ui.button size="sm" wire:click="approveGuests" data-approve-guests>Approve &amp; send to kitchen</x-ui.button></span>
        </x-ui.alert>
    @endif

    <div class="grid gap-4 lg:grid-cols-5">
        @if ($open)
            <div class="space-y-3 lg:col-span-3" data-menu>
                <div class="flex flex-wrap gap-1.5">
                    <button type="button" wire:click="$set('category', '')" @class(['rounded-full px-3 py-1 text-sm font-semibold', 'bg-primary text-on-primary' => $category === '', 'bg-surface-sunken text-ink-muted' => $category !== ''])>All</button>
                    @foreach ($categories as $cat)
                        <button type="button" wire:key="cat-{{ $cat->id }}" wire:click="$set('category', '{{ $cat->id }}')" @class(['rounded-full px-3 py-1 text-sm font-semibold', 'bg-primary text-on-primary' => $category === (string) $cat->id, 'bg-surface-sunken text-ink-muted' => $category !== (string) $cat->id])>{{ $cat->name }}</button>
                    @endforeach
                </div>
                @if ($menu->isEmpty())
                    <x-ui.empty-state title="No menu items" description="Add your menu on the Menu screen." />
                @else
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 xl:grid-cols-4">
                        @foreach ($menu as $item)
                            <button type="button" wire:key="menu-{{ $item->id }}" wire:click="pick({{ $item->id }})" @disabled(! $item->is_available) data-menu-item="{{ $item->id }}"
                                @class(['rounded-xl border px-3 py-2.5 text-left shadow-soft', 'border-line bg-surface hover:border-line-strong' => $item->is_available, 'border-line bg-surface-sunken opacity-60' => ! $item->is_available])>
                                <span class="block text-sm font-semibold text-ink">{{ $item->name }}</span>
                                <span class="block text-xs text-ink-faint">Rs {{ number_format((float) $item->price, 0) }}{{ $item->is_available ? '' : ' · finished' }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
                <x-ui.field label="Sell from stock (drinks, packed items)" name="productSearch" for="productSearch">
                    <x-ui.input wire:model.live.debounce.300ms="productSearch" id="productSearch" placeholder="Type 2 letters…" />
                </x-ui.field>
                @foreach ($products as $product)
                    <button type="button" wire:key="product-{{ $product->id }}" wire:click="addProduct({{ $product->id }})" class="mr-2 rounded-full border border-line bg-surface px-3 py-1 text-sm text-ink">{{ $product->name }} · Rs {{ number_format((float) $product->price, 0) }}</button>
                @endforeach
            </div>
        @endif

        <div @class(['space-y-3', 'lg:col-span-2' => $open, 'lg:col-span-5' => ! $open])>
            <x-ui.card :padding="false">
                @if ($order->items->isEmpty())
                    <p class="px-5 py-6 text-center text-sm text-ink-faint">Nothing on the order yet. Tap an item to add it.</p>
                @else
                    <ul class="divide-y divide-line text-sm" data-order-lines>
                        @foreach ($order->items as $line)
                            <li wire:key="line-{{ $line->id }}" class="flex items-start gap-2 px-4 py-2.5" data-line="{{ $line->id }}" data-status="{{ $line->status->value }}">
                                <div class="min-w-0 flex-1">
                                    <span @class(['font-semibold', 'text-ink' => $line->status->isBillable(), 'text-ink-faint line-through' => ! $line->status->isBillable()])>{{ \App\Support\Quantity::plain($line->quantity) }} × {{ $line->name }}</span>
                                    @if ($line->modifiers)
                                        <span class="block text-xs text-ink-muted">{{ $line->modifierText() }}</span>
                                    @endif
                                    @if ($line->note)
                                        <span class="block text-xs italic text-ink-muted">“{{ $line->note }}”</span>
                                    @endif
                                    <span class="block text-xs text-ink-faint">{{ $line->status->label() }}{{ $line->kot_number ? ' · ticket '.$line->kot_number : '' }}{{ $line->void_reason ? ' · '.$line->void_reason : '' }}</span>
                                </div>
                                <span class="whitespace-nowrap text-ink">Rs {{ number_format((float) $line->unit_price * (float) $line->quantity, 0) }}</span>
                                @if ($open && $line->sale_id === null)
                                    <span class="flex items-center gap-1">
                                        @if ($line->status === \App\Enums\FoodItemStatus::Pending)
                                            <button type="button" wire:click="declineGuest({{ $line->id }})" class="text-xs font-semibold text-danger" data-decline="{{ $line->id }}">Decline</button>
                                        @elseif ($line->status === \App\Enums\FoodItemStatus::New)
                                            <button type="button" wire:click="changeQuantity({{ $line->id }}, -1)" class="rounded border border-line px-1.5 text-ink-muted" aria-label="One less">−</button>
                                            <button type="button" wire:click="changeQuantity({{ $line->id }}, 1)" class="rounded border border-line px-1.5 text-ink-muted" aria-label="One more">+</button>
                                        @elseif ($line->status->isBillable() && $canVoid)
                                            <button type="button" wire:click="askVoid({{ $line->id }})" class="text-xs font-semibold text-danger" data-void="{{ $line->id }}">Void</button>
                                        @endif
                                    </span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex justify-between border-t border-line px-4 py-2.5 text-sm font-bold text-ink"><span>Items</span><span>Rs {{ number_format($order->itemsTotal(), 2) }}</span></div>
                @endif
            </x-ui.card>

            @if ($stations->isNotEmpty())
                <x-ui.card>
                    <h3 class="text-sm font-semibold text-ink">Kitchen tickets</h3>
                    <p class="mt-1 text-xs text-ink-faint">Opens the ticket to print from the browser (on the kitchen printer, or show it on the kitchen screen).</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        @foreach ($stations as $kot => $lines)
                            <a href="{{ route('food-orders.kot', [$order, $kot]) }}" target="_blank" class="rounded-full border border-line px-3 py-1 text-xs font-semibold text-link" data-kot="{{ $kot }}">Ticket {{ $kot }}</a>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif

            @if ($open)
                <div class="text-right">
                    <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-modal', { name: 'cancel-order' })">Cancel order</x-ui.button>
                </div>
            @endif
        </div>
    </div>

    <x-ui.modal name="pick-options" max-width="md">
        @if ($picking)
            <form wire:submit="addPicked" class="space-y-4 p-6">
                <h2 class="text-lg font-bold text-ink">{{ $picking->name }}</h2>
                @if ($picking->allergen_note)
                    <p class="text-xs text-ink-muted">Allergen note from the shop: {{ $picking->allergen_note }}</p>
                @endif
                @foreach ($picking->modifierGroups as $group)
                    <fieldset wire:key="group-{{ $group->id }}">
                        <legend class="text-sm font-semibold text-ink">{{ $group->name }} <span class="font-normal text-ink-faint">{{ $group->min_choices > 0 ? '(required)' : '(optional)' }}{{ $group->max_choices > 1 ? ' up to '.$group->max_choices : '' }}</span></legend>
                        <div class="mt-1 space-y-1">
                            @foreach ($group->options as $option)
                                <label class="flex items-center gap-2 text-sm text-ink-muted" wire:key="option-{{ $option->id }}">
                                    @if ($group->max_choices === 1)
                                        <input type="radio" wire:model="picked.{{ $group->id }}" value="{{ $option->id }}" class="border-line-strong text-primary focus:ring-link">
                                    @else
                                        <input type="checkbox" wire:model="picked.{{ $group->id }}" value="{{ $option->id }}" class="rounded border-line-strong text-primary focus:ring-link">
                                    @endif
                                    {{ $option->name }}{{ (float) $option->price > 0 ? ' +Rs '.number_format((float) $option->price, 0) : '' }}
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endforeach
                <x-ui.error :messages="$errors->get('options')" />
                <div class="grid grid-cols-3 gap-3">
                    <x-ui.field label="How many" name="pickQuantity" for="pickQuantity"><x-ui.input wire:model="pickQuantity" id="pickQuantity" type="number" min="1" max="999" /></x-ui.field>
                    <x-ui.field label="Note for the kitchen" name="pickNote" for="pickNote" class="col-span-2"><x-ui.input wire:model="pickNote" id="pickNote" placeholder="Less spicy" /></x-ui.field>
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'pick-options' })">Cancel</x-ui.button><x-ui.button type="submit">Add</x-ui.button></div>
            </form>
        @endif
    </x-ui.modal>

    <x-ui.modal name="void-line" max-width="sm">
        <form wire:submit="confirmVoid" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Void this line</h2>
            <p class="text-sm text-ink-muted">The kitchen already has it. It comes off the bill and shows on the voids report.</p>
            <x-ui.field label="Why" name="voidReason" for="voidReason"><x-ui.input wire:model="voidReason" id="voidReason" placeholder="Customer changed their mind" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'void-line' })">Keep it</x-ui.button><x-ui.button type="submit" variant="danger">Void</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-order" max-width="sm">
        <form wire:submit="cancelOrder" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Cancel this order</h2>
            <x-ui.field label="Why" name="cancelReason" for="cancelReason" help="Needed when the kitchen already has some of it."><x-ui.input wire:model="cancelReason" id="cancelReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-order' })">Keep it</x-ui.button><x-ui.button type="submit" variant="danger">Cancel order</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="move-table" max-width="sm">
        <form wire:submit="moveTable" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Move to another table</h2>
            <x-ui.field label="Table" name="tableId" for="moveTo">
                <select wire:model="moveTo" id="moveTo" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($freeTables as $table)
                        <option value="{{ $table->id }}">{{ $table->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'move-table' })">Cancel</x-ui.button><x-ui.button type="submit">Move</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="order-details" max-width="lg">
        <form wire:submit="saveDetails" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Order details</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Taken by" name="waiterId" for="detailWaiter" help="Tips go to them.">
                    <select wire:model="waiterId" id="detailWaiter" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Nobody chosen</option>
                        @foreach ($staff as $person)
                            <option value="{{ $person->id }}">{{ $person->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Customer" name="customerId" for="detailCustomer" help="Needed to leave part of the bill on their account.">
                    <select wire:model="customerId" id="detailCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Walk-in</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                @if ($order->order_type === \App\Enums\FoodOrderType::DineIn)
                    <x-ui.field label="Guests" name="guests" for="detailGuests"><x-ui.input wire:model="guests" id="detailGuests" type="number" min="1" max="99" /></x-ui.field>
                @endif
                <x-ui.field label="Note" name="note" for="detailNote"><x-ui.input wire:model="note" id="detailNote" /></x-ui.field>
            </div>
            @if ($order->order_type === \App\Enums\FoodOrderType::Delivery)
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Name" name="deliveryName" for="deliveryName"><x-ui.input wire:model="deliveryName" id="deliveryName" /></x-ui.field>
                    <x-ui.field label="Mobile" name="deliveryPhone" for="deliveryPhone"><x-ui.input wire:model="deliveryPhone" id="deliveryPhone" inputmode="tel" /></x-ui.field>
                    <x-ui.field label="Address" name="deliveryAddress" for="deliveryAddress" class="sm:col-span-2"><x-ui.input wire:model="deliveryAddress" id="deliveryAddress" /></x-ui.field>
                    <x-ui.field label="Delivery charge (Rs)" name="deliveryCharge" for="deliveryCharge"><x-ui.input wire:model="deliveryCharge" id="deliveryCharge" type="number" min="0" step="1" /></x-ui.field>
                </div>
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'order-details' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="bill-order" max-width="2xl">
        <div class="space-y-4 p-6" data-bill-dialog>
            @if ($billedSaleIds !== [])
                <h2 class="text-lg font-bold text-ink">Billed</h2>
                <div class="flex flex-wrap gap-2">
                    @foreach ($billedSaleIds as $saleId)
                        <a href="{{ route('food-orders.receipt', $saleId) }}" target="_blank" class="rounded-full border border-line px-3 py-1 text-sm font-semibold text-link" data-receipt="{{ $saleId }}">Print receipt {{ 'INV-'.str_pad((string) $saleId, 6, '0', STR_PAD_LEFT) }}</a>
                    @endforeach
                </div>
                @if ($order->order_type === \App\Enums\FoodOrderType::Delivery)
                    <p class="text-sm text-ink-muted">Send it out with a rider from <a href="{{ route('riders.index') }}" class="font-semibold text-link hover:underline" wire:navigate>Riders</a>.</p>
                @endif
                <div class="flex justify-end"><a href="{{ route('food-orders.index') }}" wire:navigate class="ui-btn inline-flex items-center rounded-full bg-primary px-4 py-2 text-sm font-semibold text-on-primary shadow-soft" data-bill-done>Done</a></div>
            @else
                <div class="flex items-center justify-between">
                    <h2 class="text-lg font-bold text-ink">Bill {{ $order->label() }}</h2>
                    <span class="flex gap-2">
                        @if ($equal === null)
                            <x-ui.button size="sm" variant="secondary" wire:click="addShare" data-add-share>Split: add a share</x-ui.button>
                            <x-ui.button size="sm" variant="secondary" wire:click="splitEqually" data-split-equally>Split equally</x-ui.button>
                        @else
                            <x-ui.button size="sm" variant="secondary" wire:click="splitByItems" data-split-by-items>Split by items</x-ui.button>
                        @endif
                    </span>
                </div>
                <x-ui.error :messages="$errors->get('shares')" />
                @if ($equal !== null)
                    <x-food.equal-split :equal="$equal" :figures="$equalFigures" :accounts="$accounts" :tips-on="$tipsOn" />
                @else
                @if (count($shares) > 1)
                    <x-ui.table :headers="array_merge(['Item'], array_map(fn ($i) => 'Share '.($i + 1), array_keys($shares)))">
                        @foreach ($order->items->filter(fn ($l) => $l->status->isBillable() && $l->sale_id === null) as $line)
                            <tr wire:key="split-{{ $line->id }}">
                                <td class="px-3 py-2 text-sm text-ink">{{ \App\Support\Quantity::plain($line->quantity) }} × {{ $line->name }}</td>
                                @foreach ($shares as $s => $share)
                                    <td class="px-3 py-2 text-sm">
                                        <span class="inline-flex items-center gap-1">
                                            <span class="w-6 text-center font-semibold text-ink">{{ $share['quantities'][$line->id] ?? 0 }}</span>
                                            @if ($s > 0)
                                                <button type="button" wire:click="moveOne({{ $line->id }}, {{ $s }}, 0)" class="rounded border border-line px-1 text-ink-muted" aria-label="Back to share 1">−</button>
                                                <button type="button" wire:click="moveOne({{ $line->id }}, 0, {{ $s }})" class="rounded border border-line px-1 text-ink-muted" aria-label="Move one here" data-move="{{ $line->id }}-{{ $s }}">+</button>
                                            @endif
                                        </span>
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </x-ui.table>
                @endif
                <div class="grid gap-3 sm:grid-cols-2">
                    @foreach ($shares as $s => $share)
                        <x-ui.card wire:key="share-{{ $s }}" data-share="{{ $s }}">
                            <div class="flex items-center justify-between">
                                <h3 class="text-sm font-bold text-ink">{{ count($shares) > 1 ? 'Share '.($s + 1) : 'The bill' }}</h3>
                                @if ($s > 0)
                                    <button type="button" wire:click="removeShare({{ $s }})" class="text-xs text-ink-faint">Remove</button>
                                @endif
                            </div>
                            <div class="mt-2 grid grid-cols-2 gap-2">
                                <x-ui.field label="Discount (Rs)" name="shares.{{ $s }}.discount" for="shareDiscount{{ $s }}"><x-ui.input wire:model.live.debounce.400ms="shares.{{ $s }}.discount" id="shareDiscount{{ $s }}" type="number" min="0" step="1" /></x-ui.field>
                                @if ($tipsOn)
                                    <x-ui.field label="Tip (Rs)" name="shares.{{ $s }}.tip" for="shareTip{{ $s }}"><x-ui.input wire:model.live.debounce.400ms="shares.{{ $s }}.tip" id="shareTip{{ $s }}" type="number" min="0" step="1" /></x-ui.field>
                                @endif
                                <x-ui.field label="Paid by" name="shares.{{ $s }}.method" for="shareMethod{{ $s }}" class="col-span-2">
                                    <select wire:model.live="shares.{{ $s }}.method" id="shareMethod{{ $s }}" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                        <option value="cash">Cash</option>
                                        @foreach ($accounts as $account)
                                            <option value="{{ $account->id }}">Card / wallet: {{ $account->name }}</option>
                                        @endforeach
                                        <option value="unpaid">Not paid now (rider collects, or on account)</option>
                                    </select>
                                </x-ui.field>
                            </div>
                            <x-ui.error :messages="$errors->get('shares.'.$s.'.tip')" />
                            <x-ui.error :messages="$errors->get('shares.'.$s.'.amount_paid')" />
                            @php($p = $previews[$s] ?? null)
                            @if ($p)
                                <dl class="mt-3 space-y-0.5 text-sm" data-share-figures="{{ $s }}">
                                    <div class="flex justify-between text-ink-muted"><dt>Items</dt><dd>Rs {{ number_format($p['items'], 2) }}</dd></div>
                                    @if ($p['discount'] > 0)<div class="flex justify-between text-ink-muted"><dt>Discount</dt><dd>− Rs {{ number_format($p['discount'], 2) }}</dd></div>@endif
                                    @if ($p['service_charge'] > 0)<div class="flex justify-between text-ink-muted"><dt>Service charge</dt><dd>Rs {{ number_format($p['service_charge'], 2) }}</dd></div>@endif
                                    @if ($p['tax_amount'] > 0)<div class="flex justify-between text-ink-muted"><dt>Sales tax {{ rtrim(rtrim(number_format((float) $p['tax_rate'], 2), '0'), '.') }}%{{ $p['tax_inclusive'] ? ' (in prices)' : '' }}</dt><dd>Rs {{ number_format($p['tax_amount'], 2) }}</dd></div>@endif
                                    @if ($p['delivery'] > 0)<div class="flex justify-between text-ink-muted"><dt>Delivery</dt><dd>Rs {{ number_format($p['delivery'], 2) }}</dd></div>@endif
                                    @if ($p['tip'] > 0)<div class="flex justify-between text-ink-muted"><dt>Tip</dt><dd>Rs {{ number_format($p['tip'], 2) }}</dd></div>@endif
                                    <div class="flex justify-between border-t border-line pt-1 font-bold text-ink"><dt>Total</dt><dd>Rs {{ number_format($p['total'], 2) }}</dd></div>
                                    @if ($p['deposit'] > 0)<div class="flex justify-between text-ink-muted" data-booking-deposit><dt>Booking deposit</dt><dd>− Rs {{ number_format($p['deposit'], 2) }}</dd></div><div class="flex justify-between font-semibold text-ink"><dt>To pay</dt><dd>Rs {{ number_format($p['due'], 2) }}</dd></div>@endif
                                </dl>
                            @endif
                        </x-ui.card>
                    @endforeach
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'bill-order' })">Cancel</x-ui.button><x-ui.button wire:click="bill" data-confirm-bill>Bill {{ count($shares) > 1 ? count($shares).' shares' : '' }}</x-ui.button></div>
                @endif
            @endif
        </div>
    </x-ui.modal>
</div>
