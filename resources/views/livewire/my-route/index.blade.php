<?php

use App\Actions\LoadSheets;
use App\Actions\SalesOrders;
use App\Enums\SalesOrderStatus;
use App\Livewire\Concerns\BooksOrderLines;
use App\Livewire\Concerns\CapturesBookingLocation;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\ShopAccount;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CreditControl;
use App\Services\Billing\Entitlements;
use App\Support\FieldRep;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * My Route: the order booker's and van salesman's phone screen. Book: their
 * route's customers in visiting order, tap one, add items, book. The order is
 * the same SalesOrder the office form makes (SalesOrders::save), booked by
 * them. Deliveries: the stops on the vans they took out, each delivered with
 * a photo or the customer's signature (RepDeliveryController, sent again
 * when the connection drops) or brought back. Booking records where the
 * phone was, if the booker allows it (CapturesBookingLocation); nothing tracks
 * them between bookings.
 */
new #[Layout('layouts.rider')] #[Title('My Route')] class extends Component
{
    use BooksOrderLines, CapturesBookingLocation, Toasts;

    public string $tab = 'book';
    public string $routeId = '';
    public string $customerId = '';
    public string $search = '';
    public string $deliveryDate = '';
    public string $note = '';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        $this->routeId = (string) (FieldRep::routes(Auth::user())->first()?->id ?? '');
        $this->tab = FieldRep::sheets(Auth::user())->isNotEmpty() && $this->routeId === '' ? 'deliver' : 'book';
    }

    public function show(string $tab): void
    {
        $this->tab = $tab === 'deliver' ? 'deliver' : 'book';
    }

    /** One of this person's routes, or null. */
    protected function chosenRoute(): ?DeliveryRoute
    {
        return FieldRep::routes(Auth::user())->firstWhere('id', (int) $this->routeId);
    }

    /** The customer being booked for, only while they are on the chosen route. */
    protected function customer(): ?Customer
    {
        $route = $this->chosenRoute();

        return $route && ctype_digit($this->customerId)
            ? Customer::query()->where('route_id', $route->id)->find((int) $this->customerId)
            : null;
    }

    public function updatedRouteId(): void
    {
        $this->leaveCustomer();
    }

    public function chooseCustomer(int $customerId): void
    {
        $this->customerId = (string) $customerId;
        abort_if($this->customer() === null, 404);
        $this->lines = [];
        $this->search = '';
        $this->note = '';
        $this->deliveryDate = CarbonImmutable::parse(BatchExpiry::today())->addDay()->toDateString();
        $this->resetErrorBag();
    }

    public function leaveCustomer(): void
    {
        $this->customerId = '';
        $this->lines = [];
        $this->search = '';
        $this->location = [];
        $this->resetErrorBag();
    }

    public function book(): void
    {
        $customer = $this->customer() ?? abort(404);
        $route = $this->chosenRoute();

        $this->validate([
            'lines' => ['required', 'array', 'min:1'],
            'deliveryDate' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ] + self::lineRules(), ['lines.required' => 'Add at least one item.'], ['deliveryDate' => 'delivery date']);

        // The rep books their own orders; the owner booking for someone off sick books it as the route's.
        $bookerId = Auth::user()->is_owner ? ($route->booker_id ?? Auth::id()) : Auth::id();
        $order = SalesOrders::save(null, $customer->id, $this->orderLines(), $bookerId, $this->deliveryDate ?: null, $this->note, Auth::id());
        SalesOrders::recordLocation($order, $this->bookingLocation());

        $this->toastSuccess($order->number().' booked for '.$customer->name.'.');
        $this->leaveCustomer();
    }

    public function bringBack(int $orderId): void
    {
        $order = FieldRep::stop(Auth::user(), $orderId) ?? abort(404);
        LoadSheets::bringBack($order);
        $this->toastSuccess($order->number().' comes back on the van. It stays booked for another day.');
    }

    public function with(): array
    {
        $user = Auth::user();
        $route = $this->chosenRoute();
        $customer = $this->customer();
        $sheets = FieldRep::sheets($user);
        $stops = $sheets->mapWithKeys(fn ($sheet) => [$sheet->id => LoadSheets::stops($sheet)->load('lines')]);
        $customers = $route && $customer === null
            ? Customer::query()->where('route_id', $route->id)->orderByRaw('route_sequence IS NULL')->orderBy('route_sequence')->orderBy('name')->get()
            : collect();
        $total = $this->orderTotal();

        return [
            'user' => $user,
            'shop' => $user->shop,
            'routes' => FieldRep::routes($user),
            'route' => $route,
            'today' => strtolower(now(Entitlements::TIMEZONE)->format('D')),
            'customer' => $customer,
            'customers' => $customers,
            // Who already has an order waiting, so it isn't booked twice.
            'booked' => $customers->isEmpty() ? collect() : SalesOrder::query()
                ->whereIn('customer_id', $customers->pluck('id'))
                ->where('status', SalesOrderStatus::Booked->value)
                ->pluck('customer_id')
                ->flip(),
            'results' => $customer && $this->search !== ''
                ? Product::query()->whereNull('archived_at')->where('name', 'like', "%{$this->search}%")->orderBy('name')->limit(8)->get()
                : collect(),
            'total' => $total,
            'credit' => $customer ? CreditControl::check($customer, $total) : null,
            'sheets' => $sheets,
            'stops' => $stops,
            'waiting' => $stops->flatten()->filter(fn (SalesOrder $order) => FieldRep::isWaiting($order))->count(),
            'accounts' => ShopAccount::query()->orderBy('name')->get(),
            'canLeave' => ! $user->is_rider,
        ];
    }
}; ?>

@php($field = 'block w-full rounded-lg border-line-strong bg-surface text-base text-ink focus:border-link focus:ring-link')
<div class="mx-auto min-h-screen max-w-xl pb-10" data-my-route>
    <header class="sticky top-0 z-20 border-b border-line bg-surface/95 px-4 py-3 backdrop-blur">
        <div class="flex items-center justify-between gap-3">
            <div class="min-w-0"><h1 class="truncate text-base font-bold text-ink">{{ $user->name }}</h1><p class="truncate text-xs text-ink-faint">{{ $shop->invoiceDisplayName() }}</p></div>
            <div class="flex shrink-0 items-center gap-3 text-sm font-semibold">
                <button type="button" wire:click="$refresh" class="text-link">Refresh</button>
                <a href="{{ route('dashboard') }}" class="text-link">Back to the app</a>
            </div>
        </div>
        <nav class="mt-3 grid grid-cols-2 gap-2" aria-label="My route">
            @foreach (['book' => 'Book orders', 'deliver' => 'Deliveries ('.$waiting.')'] as $key => $label)
                <button type="button" wire:click="show('{{ $key }}')"
                    @class(['rounded-lg px-2 py-2 text-sm font-semibold', 'bg-primary text-on-primary' => $tab === $key, 'bg-surface-sunken text-ink-muted' => $tab !== $key])
                    @if ($tab === $key) aria-current="true" @endif data-tab="{{ $key }}">{{ $label }}</button>
            @endforeach
        </nav>
    </header>

    <main class="space-y-4 px-4 pt-4">
        @if ($tab === 'book')
            @if ($routes->isEmpty())
                <p class="rounded-2xl border border-line bg-surface p-4 text-sm text-ink-muted">No route is given to you to book. The owner sets the booker on each route (Routes).</p>
            @elseif ($customer === null)
                <label class="block text-sm font-semibold text-ink">Route
                    <select wire:model.live="routeId" class="mt-1 {{ $field }}" data-route-picker>
                        @foreach ($routes as $item)
                            <option value="{{ $item->id }}">{{ $item->name }}{{ FieldRep::visitsOn($item, $today) ? ' · today' : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <ul class="divide-y divide-line overflow-hidden rounded-2xl border border-line bg-surface" data-route-customers>
                    @forelse ($customers as $item)
                        <li wire:key="customer-{{ $item->id }}">
                            <button type="button" wire:click="chooseCustomer({{ $item->id }})"
                                class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left" data-route-customer="{{ $item->id }}">
                                <span class="min-w-0">
                                    <span class="block truncate text-base font-semibold text-ink">{{ $item->route_sequence ? $item->route_sequence.'. ' : '' }}{{ $item->displayName() }}</span>
                                    @if ($item->address)<span class="block truncate text-sm text-ink-faint">{{ $item->address }}</span>@endif
                                </span>
                                @if ($booked->has($item->id))<x-ui.badge variant="success">Booked</x-ui.badge>@endif
                            </button>
                        </li>
                    @empty
                        <li class="px-4 py-3 text-sm text-ink-muted">No customers on this route yet.</li>
                    @endforelse
                </ul>
            @else
                @include('livewire.my-route.partials.booking')
            @endif
        @else
            @include('livewire.my-route.partials.deliveries')
        @endif
    </main>
</div>
