<?php

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/** All that someone who hasn't been given a branch can open (EnsureShopUser sends them here). */
new #[Layout('layouts.guest')] class extends Component
{
    public function mount(): void
    {
        if (! Auth::user()->hasNoBranch()) {
            $this->redirect('/');
        }
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }
}; ?>

<div data-no-branch>
    <h1 class="text-xl font-bold text-ink">You don't have a branch yet</h1>
    <p class="mt-2 text-sm text-ink-muted">Your login for {{ auth()->user()->shop?->name }} works, but nobody has chosen which branch you can see. Ask the owner to choose it on the Team screen, then open this page again.</p>
    <div class="mt-6 flex gap-3">
        <x-ui.button href="{{ route('no-branch') }}">Check Again</x-ui.button>
        <x-ui.button type="button" variant="secondary" wire:click="logout">Sign Out</x-ui.button>
    </div>
</div>
