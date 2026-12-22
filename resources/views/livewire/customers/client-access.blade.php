<?php

use App\Actions\ClientAccess;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\Toasts;
use App\Models\ClientLogin;
use App\Models\Customer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/** On a client's page: who there can sign in to the client portal. Giving a login shows them amounts and lets them approve, so it needs Sales access. */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $customerId;

    #[Locked]
    public ?int $loginId = null;
    public string $name = '';
    public string $login = '';
    public string $password = '';
    public bool $isActive = true;

    public function boot(): void
    {
        abort_unless(ClientAccess::offered(Auth::user()->shop), 404);
    }

    protected function authorizeChange(): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::Sales), 403);
    }

    protected function logins()
    {
        return ClientLogin::query()->where('customer_id', $this->customerId);
    }

    public function editLogin(?int $id = null): void
    {
        $this->authorizeChange();
        $login = $id === null ? null : $this->logins()->findOrFail($id);
        $this->loginId = $login?->id;
        [$this->name, $this->login, $this->isActive] = [(string) $login?->name, (string) $login?->login, $login?->is_active ?? true];
        $this->password = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'client-login');
    }

    public function saveLogin(): void
    {
        $this->authorizeChange();
        $this->resetErrorBag();

        try {
            ClientAccess::saveLogin(
                Customer::findOrFail($this->customerId),
                ['name' => $this->name, 'login' => $this->login, 'password' => $this->password, 'is_active' => $this->isActive],
                $this->loginId === null ? null : $this->logins()->findOrFail($this->loginId),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->password = '';
        $this->dispatch('close-modal', name: 'client-login');
        $this->toastSuccess('Login saved. Give them the address, the login and the password.');
    }

    public function with(): array
    {
        return [
            'canEdit' => Auth::user()->hasAccessTo(ShopScreen::Sales),
            'portalUrl' => ClientAccess::portalUrl(Auth::user()->shop),
            'logins' => $this->logins()->orderBy('id')->get(),
        ];
    }
}; ?>

<div>
    <x-ui.card title="Client Portal" class="mb-6" data-client-access>
        <p class="text-sm text-ink-muted">They sign in at <a href="{{ $portalUrl }}" target="_blank" rel="noopener" class="break-all font-semibold text-link">{{ $portalUrl }}</a> to see their projects and invoices, and to approve your work. They never see other clients, tasks, hours or costs.</p>
        <ul class="mt-3 divide-y divide-line text-sm" data-client-logins>
            @foreach ($logins as $row)
                <li wire:key="login-{{ $row->id }}" class="flex items-center justify-between gap-3 py-2.5">
                    <span class="min-w-0"><span class="font-semibold text-ink">{{ $row->name }}</span>@unless ($row->is_active) <x-ui.badge variant="neutral">Off</x-ui.badge>@endunless<span class="block truncate text-xs text-ink-faint">{{ $row->login }}, {{ $row->last_login_at ? 'last in '.$row->last_login_at->diffForHumans() : 'never signed in' }}</span></span>
                    @if ($canEdit)<x-ui.button size="sm" variant="ghost" wire:click="editLogin({{ $row->id }})">Edit</x-ui.button>@endif
                </li>
            @endforeach
        </ul>
        @if ($canEdit)<x-ui.button size="sm" variant="secondary" class="mt-3" wire:click="editLogin" data-add-client-login>Add Login</x-ui.button>@endif
    </x-ui.card>

    @if ($canEdit)
        <x-ui.modal name="client-login" max-width="md">
            <form wire:submit="saveLogin" class="space-y-4 p-6" data-client-login-form>
                <h2 class="text-lg font-bold text-ink">{{ $loginId ? 'Portal login' : 'New portal login' }}</h2>
                <x-ui.field label="Name" name="name" for="clName" help="Shown beside what they approve"><x-ui.input wire:model="name" id="clName" /></x-ui.field>
                <x-ui.field label="Phone or email" name="login" for="clLogin" help="They sign in with this"><x-ui.input wire:model="login" id="clLogin" autocomplete="off" /></x-ui.field>
                <x-ui.field label="Password" name="password" for="clPassword" :help="$loginId ? 'Blank keeps the one they have' : 'At least 8 characters. They can change it later'"><x-ui.password-input wire:model="password" id="clPassword" autocomplete="new-password" /></x-ui.field>
                @if ($loginId)<x-ui.checkbox wire:model="isActive" value="1" label="Can sign in" />@endif
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'client-login' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
