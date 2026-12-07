<?php

use App\Actions\BranchStockSwitch;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * Settings > Stock per branch (owner only, Round B B4): one stock for the whole
 * shop (the default), or each branch selling only what it holds. Switching on
 * gathers everything at Main first (BranchStockSwitch, decision Q4).
 */
new class extends Component
{
    use Toasts;

    public function turnOn(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $this->resetErrorBag();

        try {
            $moved = BranchStockSwitch::turnOn(Auth::user()->shop, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        \App\Support\BranchContext::current()->forget();
        $this->toastSuccess($moved->isEmpty()
            ? 'Stock per branch is on. All stock is at Main.'
            : 'Stock per branch is on. All stock is at Main now, moved on '.$moved->map->reference()->implode(', ').'.');
    }

    public function turnOff(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $this->resetErrorBag();

        try {
            BranchStockSwitch::turnOff(Auth::user()->shop);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess('Stock per branch is off. Every branch sells from the whole shop\'s stock again.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop->fresh();

        return [
            'on' => (bool) $shop->branch_stock_enabled,
            'toMove' => $shop->branch_stock_enabled ? [] : BranchStockSwitch::preview($shop),
        ];
    }
}; ?>

<x-ui.card title="Stock per branch" description="Whether each branch sells only the stock it holds, or every branch sells from the whole shop's stock." data-branch-stock-setting>
    <div class="space-y-4 text-sm">
        @if ($on)
            <p class="font-semibold text-ink" data-branch-stock-state="on">On: each branch sells only what it holds.</p>
            <p class="text-ink-muted">Stock moves between branches on a <a href="{{ route('stock-transfers.index') }}" wire:navigate class="font-semibold text-link hover:underline">transfer</a>. Product pages and stock reports show the branch picked at the top of the screen.</p>
            <p class="text-ink-faint">Switched off, every branch sells from the whole shop's stock again. Switching it back on later gathers all stock at Main again.</p>

            <x-ui.button variant="secondary" wire:click="turnOff" confirm="Every branch will sell from the whole shop's stock again." confirm-title="Switch stock per branch off?" confirm-label="Switch off" wire:loading.attr="disabled" wire:target="turnOff">Switch off</x-ui.button>
        @else
            <p class="font-semibold text-ink" data-branch-stock-state="off">Off: every branch sells from the whole shop's stock.</p>
            <p class="text-ink-muted">Switched on, each branch sells only the stock it holds, a sale short at one branch says which branches have it, and stock moves between branches on a transfer.</p>

            @if ($toMove === [])
                <p class="text-ink-faint">All stock starts at Main. Send what another branch should hold there afterwards on a transfer.</p>
            @else
                <div class="rounded-xl border border-line px-3.5 py-3" data-branch-stock-to-move>
                    <p class="font-semibold text-ink">All stock starts at Main</p>
                    <p class="mt-0.5 text-ink-muted">What the other branches' batches hold now moves to Main on a transfer each, at its own cost and dates. Send what a branch should hold back there afterwards.</p>
                    <ul class="mt-2 space-y-1 text-ink">
                        @foreach ($toMove as $row)
                            <li>{{ $row['branch'] }}{{ $row['archived'] ? ' (archived)' : '' }}: {{ $row['products'] }} {{ \Illuminate\Support\Str::plural('product', $row['products']) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <p class="text-ink-faint">Sales, stock-ins and returns already recorded stay as they are.</p>

            <x-ui.button wire:click="turnOn" confirm="All stock is gathered at Main first. Send what another branch should hold there afterwards on a transfer." confirm-title="Switch stock per branch on?" confirm-label="Switch on" wire:loading.attr="disabled" wire:target="turnOn">Switch on</x-ui.button>
        @endif

        @error('branchStock')
            <p class="text-sm font-medium text-danger" data-branch-stock-error>{{ $message }}</p>
        @enderror
    </div>
</x-ui.card>
