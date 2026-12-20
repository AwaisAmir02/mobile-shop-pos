<?php

use App\Actions\DarazImports;
use App\Enums\Integration;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Settings › Integrations › Daraz: switching it on puts the Daraz screen in the
 * menu. There is no account to sign in to: orders and payouts come in by Seller
 * Center file (App\Actions\DarazImports) until Daraz opens its own link to us.
 */
new class extends Component
{
    use Toasts;

    public function boot(): void
    {
        abort_unless(Auth::user()->hasAccessTo('settings-integrations') && Integration::Daraz->availableTo(Auth::user()->shop), 403);
    }

    public function connect(): void
    {
        DarazImports::connect(Auth::user()->shop, Auth::id());

        $this->toastSuccess('Daraz connected. It is in your menu now.');
        $this->redirectRoute('daraz.index', navigate: true);
    }

    public function disconnect(): void
    {
        DarazImports::disconnect(Auth::user()->shop);

        $this->toastSuccess('Daraz disconnected. Everything already brought in is still here.');
    }

    public function with(): array
    {
        return ['connection' => DarazImports::existing(Auth::user()->shop)];
    }
}; ?>

<x-ui.card title="Daraz" description="Bring in your Daraz orders and payouts from the files Seller Center gives you. Orders become sales here and leave your stock; payouts are recorded with what Daraz kept.">
    @if ($connection?->connected_at)
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between" data-daraz-connected>
            <div>
                <p class="flex items-center gap-2 text-sm font-medium text-ink">Daraz <x-ui.badge variant="success">Connected</x-ui.badge></p>
                <p class="mt-1 text-xs text-ink-faint">Since {{ $connection->connected_at->format('d M Y') }}. Upload files on the <a href="{{ route('daraz.index') }}" wire:navigate class="font-semibold text-link hover:underline">Daraz screen</a>.</p>
            </div>
            <x-ui.button variant="secondary" size="sm" wire:click="disconnect" confirm="Disconnect Daraz? No more files can be brought in until you connect it again. Nothing already here is deleted.">Disconnect</x-ui.button>
        </div>
    @else
        <p class="text-sm text-ink-muted">You need no password or code. In Seller Center, export your orders and your account statement, then upload both files here.</p>
        <x-ui.button class="mt-4" wire:click="connect" wire:loading.attr="disabled" data-connect-daraz>Connect Daraz</x-ui.button>
    @endif
</x-ui.card>
