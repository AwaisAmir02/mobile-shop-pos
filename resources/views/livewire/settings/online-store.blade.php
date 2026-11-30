<?php

use App\Actions\StoreConnections;
use App\Actions\WebsiteOrders;
use App\Models\MenuItem;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\ShopAccount;
use App\Models\StoreConnection;
use App\Models\StoreProduct;
use App\Models\StoreEvent;
use App\Support\Quantity;
use App\Support\StoreEvents;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new class extends Component
{
    use Toasts, WithPagination;

    public string $newName = '';

    public string $search = '';

    public ?int $selectedId = null;

    public int $safetyBuffer = 0;

    public bool $priceSync = false;

    public string $shopAccountId = '';

    public string $callbackUrl = '';

    /** Shown once, then gone: only a hash of the token is kept. */
    public ?string $shownToken = null;

    public ?string $shownSecret = null;

    public function boot(): void
    {
        abort_unless(Auth::user()->hasAccessTo('settings-integrations') && Auth::user()->shop?->online_store_enabled, 403);
    }

    public function mount(): void
    {
        $this->select(StoreConnection::ownWebsite()->orderBy('id')->value('id'));
    }

    public function select(?int $id): void
    {
        $connection = $id === null ? null : StoreConnection::ownWebsite()->find($id);

        $this->selectedId = $connection?->id;
        $this->safetyBuffer = $connection?->safety_buffer ?? 0;
        $this->priceSync = $connection?->price_sync ?? false;
        $this->shopAccountId = (string) ($connection?->shop_account_id ?? '');
        $this->callbackUrl = (string) ($connection?->callback_url ?? '');
        $this->resetPage();
    }

    protected function selected(): StoreConnection
    {
        return StoreConnection::ownWebsite()->findOrFail($this->selectedId);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function createConnection(): void
    {
        $this->validate(['newName' => ['required', 'string', 'max:100']], ['newName.required' => 'Name this store, for example its web address.']);

        $created = StoreConnections::create(Auth::user()->shop_id, $this->newName, Auth::id());

        $this->shownToken = $created['token'];
        $this->shownSecret = $created['secret'];
        $this->reset('newName');
        $this->select($created['connection']->id);
        $this->toastSuccess('Store connected. Copy the token and secret now.');
    }

    public function newToken(): void
    {
        $this->shownToken = StoreConnections::issueToken($this->selected());
        $this->shownSecret = null;
        $this->toastSuccess('New API token made. The old one has stopped working.');
    }

    public function newSecret(): void
    {
        $this->shownSecret = StoreConnections::rotateSecret($this->selected());
        $this->shownToken = null;
        $this->toastSuccess('New signing secret made. The old one keeps working for '.StoreConnections::SECRET_OVERLAP_HOURS.' hours.');
    }

    public function hideCredentials(): void
    {
        $this->reset('shownToken', 'shownSecret');
    }

    public function pause(): void
    {
        StoreConnections::pause($this->selected());
        $this->toastSuccess('Connection paused. The store should stop selling.');
    }

    public function resume(): void
    {
        StoreConnections::resume($this->selected());
        $this->toastSuccess('Connection resumed.');
    }

    public function removeConnection(): void
    {
        StoreConnections::remove($this->selected());
        $this->hideCredentials();
        $this->select(StoreConnection::ownWebsite()->orderBy('id')->value('id'));
        $this->toastSuccess('Connection removed. Its token no longer works.');
    }

    public function saveSettings(): void
    {
        $this->validate([
            'safetyBuffer' => ['required', 'integer', 'min:0', 'max:100000'],
            'shopAccountId' => ['nullable', 'integer', Rule::exists('shop_accounts', 'id')->where('shop_id', Auth::user()->shop_id)],
        ]);

        StoreConnections::updateSettings($this->selected(), $this->priceSync, $this->safetyBuffer, $this->shopAccountId !== '' ? (int) $this->shopAccountId : null);
        $this->toastSuccess('Settings saved.');
    }

    public function saveCallbackUrl(): void
    {
        $this->validate(['callbackUrl' => ['nullable', 'string', 'max:500']]);

        StoreConnections::setCallbackUrl($this->selected(), $this->callbackUrl);
        $this->toastSuccess($this->callbackUrl === '' ? 'Updates to the store are off.' : 'Saved. The store will get its first update within a minute or so.');
    }

    public function resumeDelivery(): void
    {
        StoreEvents::resumeDelivery($this->selected());
        $this->toastSuccess('Updates to the store will start again within a minute or so.');
    }

    public function togglePublished(int $productId): void
    {
        $connection = $this->selected();
        $product = Product::findOrFail($productId);
        $row = StoreProduct::where('store_connection_id', $connection->id)->where('product_id', $product->id)->first();

        try {
            $row?->published ? StoreConnections::unpublish($connection, $product) : StoreConnections::publish($connection, collect([$product]));
        } catch (ValidationException $e) {
            $this->toastError($e->validator->errors()->first());
        }
    }

    public function publishAll(): void
    {
        $connection = $this->selected();
        $count = 0;

        Product::publishableOnline()->orderBy('id')->chunkById(200, function ($products) use ($connection, &$count) {
            StoreConnections::publish($connection, $products);
            $count += $products->count();
        });

        $this->toastSuccess("{$count} products published.");
    }

    public function saveSku(int $productId, string $sku): void
    {
        $this->resetErrorBag();

        try {
            StoreConnections::setExternalSku($this->selected(), Product::findOrFail($productId), mb_substr($sku, 0, 100));
        } catch (ValidationException $e) {
            $this->toastError($e->validator->errors()->first());
        }
    }

    public function turnOnFeed(): void
    {
        StoreConnections::setFeed($this->selected(), true);
        $this->toastSuccess('Public feed on. Its address goes in your website\'s page.');
    }

    public function turnOffFeed(): void
    {
        StoreConnections::setFeed($this->selected(), false);
        $this->toastSuccess('Public feed and order page off.');
    }

    public function newFeedKey(): void
    {
        StoreConnections::newFeedKey($this->selected());
        $this->toastSuccess('New feed key. The old addresses have stopped working: update your website.');
    }

    public function setOrderPage(bool $on): void
    {
        StoreConnections::setOrderPage($this->selected(), $on);
        $this->toastSuccess($on ? 'Order page on.' : 'Order page off.');
    }

    public function shareGuide(): void
    {
        StoreConnections::shareGuide($this->selected());
        $this->toastSuccess('Link ready. Send it to whoever builds your website.');
    }

    public function stopGuide(): void
    {
        StoreConnections::stopGuide($this->selected());
        $this->toastSuccess('The link has stopped working.');
    }

    public function sendTestOrder(): void
    {
        $order = WebsiteOrders::sendTest($this->selected());
        $this->toastSuccess('Test order '.$order->external_order_id.' is waiting in Online Store Orders.');
    }

    public function with(): array
    {
        $connection = $this->selectedId === null ? null : StoreConnection::ownWebsite()->find($this->selectedId);

        $products = $connection === null ? null : Product::publishableOnline()
            ->when($this->search !== '', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))
            ->orderBy('name')
            ->paginate(25);

        return [
            'connections' => StoreConnection::ownWebsite()->orderBy('id')->get(),
            'accounts' => ShopAccount::query()->orderBy('name')->get(),
            'recentEvents' => $connection === null ? collect() : StoreEvent::where('store_connection_id', $connection->id)->latest('id')->limit(10)->get(),
            'connection' => $connection,
            'activeToken' => $connection?->tokens()->whereNull('revoked_at')->latest('id')->first(),
            'products' => $products,
            'rows' => $connection === null ? collect() : StoreProduct::where('store_connection_id', $connection->id)->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id'),
            'publishedCount' => $connection === null ? 0 : StoreProduct::where('store_connection_id', $connection->id)->where('published', true)->count(),
            'menuCount' => $connection !== null && Auth::user()->shop?->isFood() ? MenuItem::query()->onWebsite()->count() : null,
            'excludedCount' =>Product::whereNull('archived_at')->count() - Product::publishableOnline()->count(),
        ];
    }
}; ?>

<div class="space-y-6">
    <x-ui.card title="Online store" description="Connect your own online store. It reads your published products and live stock, and sends its orders here. Stock in HisabOKitab is always the true figure; the store can't change it.">
        <p class="mb-4 text-sm text-ink-muted">Your website's developer can do the rest alone: <a href="{{ route('developers.store-api') }}" target="_blank" rel="noopener" class="font-semibold text-link hover:underline">developer guide</a>.</p>
        <form wire:submit="createConnection" class="flex flex-col gap-3 sm:flex-row sm:items-end">
            <div class="flex-1">
                <x-ui.field label="New connection" name="newName" for="newStoreName">
                    <x-ui.input wire:model="newName" id="newStoreName" placeholder="myshop.pk" maxlength="100" />
                </x-ui.field>
            </div>
            <x-ui.button type="submit">Connect a store</x-ui.button>
        </form>

        @if ($connections->count() > 1)
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($connections as $option)
                    <x-ui.button size="sm" :variant="$option->id === $selectedId ? 'primary' : 'secondary'" wire:click="select({{ $option->id }})" wire:key="connection-{{ $option->id }}">{{ $option->name }}</x-ui.button>
                @endforeach
            </div>
        @endif

        @if ($connections->isEmpty())
            <p class="mt-4 text-sm text-ink-faint">No store connected yet.</p>
        @endif
    </x-ui.card>

    @if ($shownToken || $shownSecret)
        <x-ui.alert variant="warning">
            <p class="font-semibold">Copy these now. They won't be shown again.</p>
            @if ($shownToken)
                <p class="mt-2 text-sm">API token</p>
                <code class="block break-all text-xs">{{ $shownToken }}</code>
            @endif
            @if ($shownSecret)
                <p class="mt-2 text-sm">Signing secret</p>
                <code class="block break-all text-xs">{{ $shownSecret }}</code>
            @endif
            <div class="mt-3">
                <x-ui.button size="sm" variant="secondary" wire:click="hideCredentials">I've copied them</x-ui.button>
            </div>
        </x-ui.alert>
    @endif

    @if ($connection)
        <x-ui.card :title="$connection->name" description="Give your store's developer the API token, the signing secret and the connection ID.">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="space-y-1 text-sm text-ink-muted">
                    <div class="flex items-center gap-2">
                        <x-ui.badge :variant="$connection->isLive() ? 'success' : 'warning'">{{ $connection->isLive() ? 'Active' : 'Paused' }}</x-ui.badge>
                        <code class="text-xs">{{ $connection->public_id }}</code>
                    </div>
                    <p>API token: <code class="text-xs">{{ $activeToken?->token_prefix }}…</code>{{ $activeToken?->last_used_at ? ', last used '.$activeToken->last_used_at->diffForHumans() : ', not used yet' }}</p>
                    <p>{{ number_format($publishedCount) }} products published</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button size="sm" variant="secondary" wire:click="newToken" confirm="Make a new API token? The current one stops working straight away.">New token</x-ui.button>
                    <x-ui.button size="sm" variant="secondary" wire:click="newSecret" confirm="Make a new signing secret? The current one keeps working for {{ StoreConnections::SECRET_OVERLAP_HOURS }} hours.">New secret</x-ui.button>
                    @if ($connection->status === StoreConnection::ACTIVE)
                        <x-ui.button size="sm" variant="secondary" wire:click="pause" confirm="Pause this connection? The store should stop selling until you resume.">Pause</x-ui.button>
                    @else
                        <x-ui.button size="sm" variant="secondary" wire:click="resume">Resume</x-ui.button>
                    @endif
                    <x-ui.button size="sm" variant="danger" wire:click="removeConnection" confirm="Remove this connection for good? Its token stops working and it can't be brought back.">Remove</x-ui.button>
                </div>
            </div>

            <form wire:submit="saveSettings" class="mt-6 grid gap-4 border-t border-line pt-5 sm:grid-cols-2">
                <x-ui.field label="Safety buffer" name="safetyBuffer" for="storeSafetyBuffer">
                    <x-ui.input wire:model="safetyBuffer" id="storeSafetyBuffer" type="number" min="0" />
                    <p class="mt-1 text-xs text-ink-faint">Keep this many of each product back from the store, to reduce overselling.</p>
                </x-ui.field>
                <label class="flex items-start gap-2 text-sm text-ink-muted">
                    <input type="checkbox" wire:model="priceSync" class="mt-1 rounded border-line-strong">
                    <span>
                        Send prices to the store
                        <span class="block text-xs text-ink-faint">Off means the store sets its own prices. On sends the price of the next batch to sell, which can change when a batch runs out.</span>
                    </span>
                </label>
                {{-- Keyed by connection so switching connection re-renders the select's label. --}}
                <div wire:key="store-account-{{ $connection->id }}">
                    <x-ui.field label="Prepaid money goes to" name="shopAccountId" for="storeShopAccount">
                        <x-ui.select wire:model="shopAccountId" id="storeShopAccount">
                            <option value="">Choose when accepting each order</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->provider_type }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                </div>
                <div class="sm:col-span-2">
                    <x-ui.button type="submit" size="sm">Save settings</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <x-ui.card title="Updates to the store" description="Without this the store has to ask for changes itself. With it, stock, product and order changes are sent as they happen.">
            @if ($connection->delivery_paused_at)
                <x-ui.alert variant="danger" class="mb-4">
                    <p class="font-semibold">Updates to this store have stopped.</p>
                    <p class="mt-1 text-sm">It couldn't be reached for a day: {{ $connection->last_delivery_error }} Stock on the store may be out of date. Once it's fixed, start updates again.</p>
                    <div class="mt-3"><x-ui.button size="sm" wire:click="resumeDelivery">Start updates again</x-ui.button></div>
                </x-ui.alert>
            @endif

            <form wire:submit="saveCallbackUrl" class="flex flex-col gap-3 sm:flex-row sm:items-start">
                <div class="flex-1">
                    <x-ui.field label="Store's web address for updates" name="callbackUrl" for="storeCallbackUrl">
                        <x-ui.input wire:model="callbackUrl" id="storeCallbackUrl" placeholder="https://myshop.pk/hisabokitab/events" maxlength="500" />
                    </x-ui.field>
                </div>
                <div class="sm:pt-6"><x-ui.button type="submit">Save</x-ui.button></div>
            </form>

            @if ($connection->last_delivery_error && ! $connection->delivery_paused_at)
                <p class="mt-3 text-sm text-warning">Last problem: {{ $connection->last_delivery_error }} Trying again automatically.</p>
            @endif

            @if ($recentEvents->isNotEmpty())
                <div class="mt-5 divide-y divide-line border-t border-line">
                    @foreach ($recentEvents as $event)
                        <div class="flex items-center justify-between gap-3 py-2 text-sm" wire:key="store-event-{{ $event->id }}">
                            <span class="text-ink-muted">{{ $event->type }}</span>
                            <span class="flex items-center gap-2 text-xs text-ink-faint">
                                {{ $event->created_at->diffForHumans() }}
                                <x-ui.badge :variant="match ($event->statusLabel()) { 'Delivered' => 'success', 'Gave up' => 'danger', default => 'warning' }">{{ $event->statusLabel() }}</x-ui.badge>
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Your website" description="For a website with no backend of its own: a public feed of what you sell, and an order page we host. Neither shows your customers or takes payments." data-website-tools>
            <div class="space-y-5 text-sm">
                @if ($menuCount !== null)
                    <p class="text-ink-muted">{{ number_format($menuCount) }} menu items are on your website. Every active item is, unless you hide it on <a href="{{ route('menu.index') }}" wire:navigate class="font-semibold text-link hover:underline">Menu</a>. Items finished for today show as unavailable.</p>
                @endif

                <div>
                    <p class="font-semibold text-ink">Public feed</p>
                    @if ($connection->feed_key)
                        <p class="mt-1 text-ink-muted">Read-only, refreshed every minute, safe to put in your website's page.</p>
                        <ul class="mt-2 space-y-1 text-xs">
                            @if ($menuCount !== null)<li>Menu: <code class="break-all">{{ route('website-feed.menu', $connection->feed_key) }}</code></li>@endif
                            <li>Products: <code class="break-all">{{ route('website-feed.catalog', $connection->feed_key) }}</code></li>
                        </ul>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <x-ui.button size="sm" variant="secondary" wire:click="newFeedKey" confirm="Make a new feed key? The current addresses stop working straight away.">New key</x-ui.button>
                            <x-ui.button size="sm" variant="secondary" wire:click="turnOffFeed" confirm="Turn off the public feed? The order page goes off too.">Turn off</x-ui.button>
                        </div>
                    @else
                        <div class="mt-2"><x-ui.button size="sm" variant="secondary" wire:click="turnOnFeed">Turn on public feed</x-ui.button></div>
                    @endif
                </div>

                <div class="border-t border-line pt-4">
                    <p class="font-semibold text-ink">Order page</p>
                    <p class="mt-1 text-ink-muted">A page we host where customers order {{ $menuCount !== null ? 'from your menu' : 'your published products' }} and pay cash on delivery or collection. Orders arrive in Online Store Orders.</p>
                    @if ($connection->order_page && $connection->feed_key)
                        <p class="mt-2 text-xs"><a href="{{ route('website-order.show', $connection->feed_key) }}" target="_blank" rel="noopener" class="break-all font-semibold text-link">{{ route('website-order.show', $connection->feed_key) }}</a></p>
                        <code class="mt-2 block break-all text-xs">{{ '<iframe src="'.route('website-order.show', $connection->feed_key).'" style="width:100%;height:900px;border:0" title="Order online"></iframe>' }}</code>
                        <div class="mt-2"><x-ui.button size="sm" variant="secondary" wire:click="setOrderPage(false)">Turn off order page</x-ui.button></div>
                    @else
                        <div class="mt-2"><x-ui.button size="sm" variant="secondary" wire:click="setOrderPage(true)">Turn on order page</x-ui.button></div>
                    @endif
                </div>

                <div class="border-t border-line pt-4">
                    <p class="font-semibold text-ink">Developer guide</p>
                    <p class="mt-1 text-ink-muted">One page for whoever builds your website, with this connection filled in and ready-made code. It never shows your API token or signing secret: give those yourself.</p>
                    @if ($connection->guide_token)
                        <p class="mt-2 text-xs"><a href="{{ route('developers.website', $connection->guide_token) }}" target="_blank" rel="noopener" class="break-all font-semibold text-link">{{ route('developers.website', $connection->guide_token) }}</a></p>
                    @endif
                    <div class="mt-2 flex flex-wrap gap-2">
                        @if ($connection->guide_token)
                            <x-ui.button size="sm" variant="secondary" wire:click="stopGuide">Stop sharing</x-ui.button>
                        @else
                            <x-ui.button size="sm" variant="secondary" wire:click="shareGuide">Share link</x-ui.button>
                        @endif
                        <x-ui.button size="sm" variant="secondary" wire:click="sendTestOrder">Send a test order</x-ui.button>
                    </div>
                </div>
            </div>
        </x-ui.card>

        <x-ui.card title="Published products" description="Only ticked products reach the store. The store's own code for a product is optional.">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex-1">
                    <x-ui.input wire:model.live.debounce.300ms="search" placeholder="Search products" aria-label="Search products" />
                </div>
                <x-ui.button size="sm" variant="secondary" wire:click="publishAll" confirm="Publish every product that can be sold online?">Publish all</x-ui.button>
            </div>

            @if ($excludedCount > 0)
                <p class="mt-3 text-xs text-ink-faint">{{ number_format($excludedCount) }} products aren't listed because they're sold by weight or length, IMEI-tracked, or SIMs.</p>
            @endif

            <div class="mt-4 divide-y divide-line">
                @forelse ($products as $product)
                    @php($row = $rows->get($product->id))
                    <div class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between" wire:key="store-product-{{ $product->id }}">
                        <label class="flex items-center gap-3 text-sm">
                            <input type="checkbox" @checked($row?->published) wire:click="togglePublished({{ $product->id }})" class="rounded border-line-strong">
                            <span>
                                <span class="font-medium text-ink">{{ $product->name }}</span>
                                <span class="block text-xs text-ink-faint">{{ Quantity::plain($product->stock_quantity) }} in stock</span>
                            </span>
                        </label>
                        <div class="sm:w-56">
                            <x-ui.input value="{{ $row?->external_sku }}" placeholder="Store's code (optional)" aria-label="Store's code for {{ $product->name }}" maxlength="100" wire:change="saveSku({{ $product->id }}, $event.target.value)" />
                        </div>
                    </div>
                @empty
                    <p class="py-3 text-sm text-ink-faint">No products to show.</p>
                @endforelse
            </div>

            <div class="mt-4">{{ $products->links() }}</div>
        </x-ui.card>
    @endif
</div>
