<?php

use App\Actions\AutoRenewals;
use App\Enums\ConnectionStatus;
use App\Enums\PaymentGateway;
use App\Livewire\Concerns\Toasts;
use App\Models\PaymentGatewayConnection;
use App\Models\ShopAccount;
use App\Payments\Safepay;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * The shop's own Safepay merchant account, for automatic membership renewal
 * (App\Actions\AutoRenewals). The secret key is checked with Safepay when it
 * is saved; the webhook secret proves each charge Safepay reports.
 */
new class extends Component
{
    use Toasts;

    public bool $editing = false;
    public string $secretKey = '';
    public string $webhookSecret = '';
    public string $environment = 'production';
    public string $shopAccountId = '';

    public function boot(): void
    {
        abort_unless(Auth::user()->hasAccessTo('shop-accounts') && AutoRenewals::isOn(Auth::user()->shop), 403);
    }

    protected function connection(): ?PaymentGatewayConnection
    {
        return PaymentGatewayConnection::where('gateway', PaymentGateway::Safepay->value)->first();
    }

    public function edit(): void
    {
        $connection = $this->connection();
        $this->editing = true;
        $this->secretKey = '';
        $this->webhookSecret = '';
        $this->environment = $connection?->credential('environment') ?? 'production';
        $this->shopAccountId = (string) ($connection?->shop_account_id ?? '');
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $existing = $this->connection();
        $keep = fn (string $key, string $typed) => $typed !== '' ? $typed : (string) ($existing?->credential($key) ?? '');

        $this->validate([
            'secretKey' => [$existing?->credential('secret_key') ? 'nullable' : 'required', 'string', 'max:200'],
            'webhookSecret' => [$existing?->credential('webhook_secret') ? 'nullable' : 'required', 'string', 'max:200'],
            'environment' => ['required', Rule::in(array_keys(Safepay::ENVIRONMENTS))],
            'shopAccountId' => ['required', 'integer', Rule::exists('shop_accounts', 'id')->where('shop_id', Auth::user()->shop_id)],
        ], ['shopAccountId.required' => 'Choose the account Safepay pays your money into.'], ['secretKey' => 'secret key', 'webhookSecret' => 'webhook secret']);

        $connection = $existing ?? new PaymentGatewayConnection(['gateway' => PaymentGateway::Safepay]);
        $connection->credentials = [
            'secret_key' => $keep('secret_key', trim($this->secretKey)),
            'webhook_secret' => $keep('webhook_secret', trim($this->webhookSecret)),
            'environment' => $this->environment,
        ];

        if (($problem = Safepay::keyProblem($connection)) !== null) {
            throw ValidationException::withMessages(['secretKey' => $problem]);
        }

        $connection->fill(['shop_account_id' => (int) $this->shopAccountId, 'status' => ConnectionStatus::Connected, 'connected_by' => Auth::id()])->save();

        $this->editing = false;
        $this->toastSuccess('Safepay connected. Give each membership its Safepay plan ID on the service menu.');
    }

    public function disconnect(): void
    {
        $this->connection()?->update(['status' => ConnectionStatus::Revoked, 'credentials' => []]);
        $this->toastSuccess('Safepay disconnected. Members already renewing must be cancelled in your Safepay dashboard.');
    }

    public function with(): array
    {
        $connection = $this->connection();

        return [
            'connection' => $connection,
            'accounts' => ShopAccount::query()->orderBy('name')->get(),
            'webhookUrl' => $connection ? route('payments.safepay.webhook', $connection->id) : null,
        ];
    }
}; ?>

<x-ui.card title="Automatic membership renewal" class="mt-6" data-safepay
    description="Members approve their membership once with their card in Safepay; Safepay charges it each time it's due, into your own Safepay account,
        and the renewal bill is made here. We never hold the money.">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="font-semibold text-ink">Safepay</p>
            @if ($connection?->isActive())
                <p class="text-sm text-ink-faint">
                    {{ Safepay::isSandbox($connection) ? 'Test (sandbox)' : 'Live' }}
                    · {{ $connection->last_paid_at ? 'last charge '.$connection->last_paid_at->diffForHumans() : 'connected' }}
                    @if ($connection->shopAccount) · lands in {{ $connection->shopAccount->name }} @endif
                </p>
            @else
                <p class="text-sm text-ink-faint">Not connected</p>
            @endif
        </div>
        <div class="flex gap-2">
            @if ($connection?->isActive())
                <x-ui.badge variant="success">Connected</x-ui.badge>
                @unless ($editing)
                    <x-ui.button size="sm" variant="secondary" wire:click="edit">Change</x-ui.button>
                    <x-ui.button size="sm" variant="secondary" wire:click="disconnect"
                        confirm="Disconnect Safepay? New charges are no longer recorded here.">Disconnect</x-ui.button>
                @endunless
            @elseif (! $editing)
                <x-ui.button size="sm" wire:click="edit" data-safepay-connect>Connect</x-ui.button>
            @endif
        </div>
    </div>

    @if ($connection?->isActive() && $webhookUrl)
        <p class="mt-3 text-xs text-ink-faint" data-safepay-webhook>In your Safepay dashboard, add a webhook endpoint with this address and the subscription events:
            <span class="break-all font-mono text-ink-muted">{{ $webhookUrl }}</span></p>
    @endif

    @if ($editing)
        <form wire:submit="save" class="mt-4 space-y-4 rounded-xl border border-line bg-surface-sunken/50 p-4">
            <p class="text-sm text-ink-muted">You need your own Safepay merchant account (getsafepay.com). From its dashboard, under Developer, copy the secret key, then add
                a webhook endpoint and copy its secret. Make each membership a plan under Subscriptions, with the same price and length.</p>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <x-ui.field label="Secret key" name="secretKey" for="spSecret" :help="$connection?->credential('secret_key') ? 'Leave blank to keep the saved one.' : null">
                    <x-ui.password-input wire:model="secretKey" id="spSecret" autocomplete="off" />
                </x-ui.field>
                <x-ui.field label="Webhook secret" name="webhookSecret" for="spWebhook" :help="$connection?->credential('webhook_secret') ? 'Leave blank to keep the saved one.' : null">
                    <x-ui.password-input wire:model="webhookSecret" id="spWebhook" autocomplete="off" />
                </x-ui.field>
                <x-ui.field label="Account" name="environment" for="spEnvironment">
                    <x-ui.select wire:model="environment" id="spEnvironment">
                        @foreach (Safepay::ENVIRONMENTS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Payments land in" name="shopAccountId" for="spAccount" help="The bank account Safepay pays you into, so Cash & Balances shows the money">
                    <x-ui.select wire:model="shopAccountId" id="spAccount">
                        <option value="">Choose…</option>
                        @foreach ($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->provider_type }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <div class="flex gap-2">
                <x-ui.button type="submit">Save</x-ui.button>
                <x-ui.button type="button" variant="secondary" wire:click="$set('editing', false)">Cancel</x-ui.button>
            </div>
        </form>
    @endif
</x-ui.card>
