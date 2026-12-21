<?php

use App\Actions\ShipperAccess;
use App\Enums\CourierTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\ShipperApiToken;
use App\Models\ShipperLogin;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** On a shipper's page (Courier Network N3): who there can sign in to the shipper portal, and the keys their own systems book with. */
new class extends Component
{
    use Toasts;

    public int $customerId;

    public ?int $loginId = null;
    public string $name = '';
    public string $login = '';
    public string $password = '';
    public bool $isActive = true;

    public string $tokenName = '';

    /** Shown once, straight after it is made. */
    public ?string $newToken = null;

    public function boot(): void
    {
        abort_unless($this->has(CourierTool::ShipperPortal) || $this->has(CourierTool::ShipperApi), 404);
    }

    public function editLogin(?int $id = null): void
    {
        $this->authorizeChange();
        $login = $id === null ? null : $this->logins()->findOrFail($id);
        $this->loginId = $login?->id;
        [$this->name, $this->login, $this->isActive] = [(string) $login?->name, (string) $login?->login, $login?->is_active ?? true];
        $this->password = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'shipper-login');
    }

    public function saveLogin(): void
    {
        $this->authorizeChange();
        abort_unless($this->has(CourierTool::ShipperPortal), 404);

        if ($this->attempt(fn () => ShipperAccess::saveLogin($this->customer(), ['name' => $this->name, 'login' => $this->login, 'password' => $this->password, 'is_active' => $this->isActive], $this->loginId === null ? null : $this->logins()->findOrFail($this->loginId)))) {
            $this->password = '';
            $this->dispatch('close-modal', name: 'shipper-login');
            $this->toastSuccess('Login saved. Give them the address, the login and the password.');
        }
    }

    public function createToken(): void
    {
        $this->authorizeChange();
        abort_unless($this->has(CourierTool::ShipperApi), 404);
        $this->attempt(fn () => $this->newToken = ShipperAccess::createToken($this->customer(), $this->tokenName));
        $this->tokenName = '';
    }

    public function revokeToken(int $id): void
    {
        $this->authorizeChange();
        ShipperAccess::revokeToken(ShipperApiToken::query()->where('customer_id', $this->customerId)->findOrFail($id));
        $this->newToken = null;
        $this->toastSuccess('Key turned off.');
    }

    protected function attempt(\Closure $action): bool
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(Str::camel($key), $messages[0]);
            }

            return false;
        }

        return true;
    }

    protected function has(CourierTool $tool): bool
    {
        return Auth::user()->shop->usesTool($tool);
    }

    protected function authorizeChange(): void
    {
        abort_unless(Auth::user()->hasAccessTo('parcel-setup'), 403);
    }

    protected function customer(): Customer
    {
        return Customer::findOrFail($this->customerId);
    }

    protected function logins()
    {
        return ShipperLogin::query()->where('customer_id', $this->customerId);
    }

    public function with(): array
    {
        $portal = $this->has(CourierTool::ShipperPortal);
        $api = $this->has(CourierTool::ShipperApi);

        return [
            'portal' => $portal, 'api' => $api,
            'canEdit' => Auth::user()->hasAccessTo('parcel-setup'),
            'portalUrl' => $portal ? ShipperAccess::portalUrl(Auth::user()->shop) : null,
            'logins' => $portal ? $this->logins()->orderBy('id')->get() : collect(),
            'tokens' => $api ? ShipperApiToken::query()->where('customer_id', $this->customerId)->whereNull('revoked_at')->latest('id')->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-ui.card title="Shipper Portal" class="mb-6" data-shipper-access>
        <div class="grid items-start gap-6 lg:grid-cols-2">
            @if ($portal)
                <div>
                    <p class="text-sm text-ink-muted">They sign in at <a href="{{ $portalUrl }}" target="_blank" rel="noopener" class="break-all font-semibold text-link">{{ $portalUrl }}</a> to see their parcels, COD and invoices. Nothing of your other shippers.</p>
                    <ul class="mt-3 divide-y divide-line text-sm" data-shipper-logins>
                        @foreach ($logins as $row)
                            <li wire:key="login-{{ $row->id }}" class="flex items-center justify-between gap-3 py-2.5">
                                <span class="min-w-0"><span class="font-semibold text-ink">{{ $row->name }}</span>@unless ($row->is_active) <x-ui.badge variant="neutral">Off</x-ui.badge>@endunless<span class="block truncate text-xs text-ink-faint">{{ $row->login }}, {{ $row->last_login_at ? 'last in '.$row->last_login_at->diffForHumans() : 'never signed in' }}</span></span>
                                @if ($canEdit)<x-ui.button size="sm" variant="ghost" wire:click="editLogin({{ $row->id }})">Edit</x-ui.button>@endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($canEdit)<x-ui.button size="sm" variant="secondary" class="mt-3" wire:click="editLogin">Add Login</x-ui.button>@endif
                </div>
            @endif
            @if ($api)
                <div>
                    <p class="text-sm text-ink-muted">With an API key their own system books parcels with you. <a href="{{ route('developers.courier-api') }}" target="_blank" rel="noopener" class="font-semibold text-link">Guide for their developer</a></p>
                    @if ($newToken)
                        <div class="mt-3 rounded-xl border border-warning/20 bg-warning-soft p-3 text-sm" data-new-key><p class="font-semibold text-warning">Copy it now. It isn't shown again.</p><code class="mt-1 block break-all text-ink">{{ $newToken }}</code></div>
                    @endif
                    <ul class="mt-3 divide-y divide-line text-sm" data-shipper-keys>
                        @foreach ($tokens as $token)
                            <li wire:key="key-{{ $token->id }}" class="flex items-center justify-between gap-3 py-2.5">
                                <span class="min-w-0"><span class="font-semibold text-ink">{{ $token->name }}</span><span class="block text-xs text-ink-faint">{{ $token->token_prefix }}…, {{ $token->last_used_at ? 'last used '.$token->last_used_at->diffForHumans() : 'not used yet' }}</span></span>
                                @if ($canEdit)<x-ui.button size="sm" variant="ghost" wire:click="revokeToken({{ $token->id }})" confirm="Turn off this key? Whatever uses it stops booking." confirm-label="Turn Off">Turn Off</x-ui.button>@endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($canEdit)
                        <form wire:submit="createToken" class="mt-3 flex flex-wrap items-end gap-3">
                            <div class="min-w-0 flex-1"><x-ui.field label="New API key" name="tokenName" for="tokenName"><x-ui.input wire:model="tokenName" id="tokenName" placeholder="Their website" maxlength="60" /></x-ui.field></div>
                            <x-ui.button type="submit" size="sm" variant="secondary">Make Key</x-ui.button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
    </x-ui.card>

    @if ($portal && $canEdit)
        <x-ui.modal name="shipper-login" max-width="md">
            <form wire:submit="saveLogin" class="space-y-4 p-6" data-shipper-login-form>
                <h2 class="text-lg font-bold text-ink">{{ $loginId ? 'Portal login' : 'New portal login' }}</h2>
                <x-ui.field label="Name" name="name" for="slName"><x-ui.input wire:model="name" id="slName" /></x-ui.field>
                <x-ui.field label="Phone or email" name="login" for="slLogin" help="They sign in with this"><x-ui.input wire:model="login" id="slLogin" autocomplete="off" /></x-ui.field>
                <x-ui.field label="Password" name="password" for="slPassword" :help="$loginId ? 'Blank keeps the one they have' : 'At least 8 characters. They can change it later'"><x-ui.password-input wire:model="password" id="slPassword" autocomplete="new-password" /></x-ui.field>
                @if ($loginId)<x-ui.checkbox wire:model="isActive" value="1" label="Can sign in" />@endif
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'shipper-login' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
