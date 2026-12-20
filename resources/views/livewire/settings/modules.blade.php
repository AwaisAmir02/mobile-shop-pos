<?php

use App\Enums\TypeModule;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

new class extends Component
{
    use Toasts;

    public function mount(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
    }

    public function toggle(string $module): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $shop = Auth::user()->shop;
        $module = TypeModule::tryFrom($module);
        // Only what its kind of business may switch, or what already holds records (Shop::switchableModules).
        abort_unless($module !== null && in_array($module, $shop->switchableModules(), true), 404);

        $shop->setModule($module, $on = ! $shop->showsModule($module));

        $this->toastSuccess($on ? "{$module->label()} is now in your menu." : "{$module->label()} hidden from your menu. Nothing recorded in it is deleted.");
    }

    /** A tool this kind of business may switch on for itself (BusinessCategory::optionalSharedTools): enquiries, for a gym or trainer. */
    public function toggleEnquiries(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $shop = Auth::user()->shop;
        abort_unless(in_array(\App\Enums\SharedTool::Enquiries, $shop->optionalSharedTools(), true), 404);

        $shop->forceFill(['enquiries_enabled' => ! $shop->enquiries_enabled])->save();
        $this->toastSuccess($shop->enquiries_enabled ? 'Enquiries is now in your menu.' : 'Enquiries hidden from your menu. Nothing written in it is deleted.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop->fresh();

        return [
            'modules' => $shop->switchableModules(),
            'shop' => $shop,
            'offersEnquiries' => in_array(\App\Enums\SharedTool::Enquiries, $shop->optionalSharedTools(), true),
        ];
    }
}; ?>

<x-ui.card title="Modules" description="Show only the screens your shop uses. Hiding a module never deletes its records — turn it back on any time and everything is still there.">
    @if ($shop->business_category)
        <p class="mb-4 text-sm text-ink-faint">Your shop is set up as <span class="font-medium text-ink-muted">{{ $shop->business_category->label() }}</span>.</p>
    @endif

    <ul class="divide-y divide-line rounded-lg border border-line">
        @foreach ($modules as $module)
            @php($key = $module->value)
            @php($blocked = $module->shopModule() !== null && $shop->isScreenDisabled($module->shopModule()->mainScreen()))
            @php($visible = $shop->showsModule($module))
            <li class="flex items-center justify-between gap-4 px-4 py-3" wire:key="module-{{ $key }}" data-module="{{ $key }}">
                <div>
                    <p class="text-sm font-medium text-ink">{{ $module->label() }}</p>
                    <p class="text-xs text-ink-faint">{{ $blocked ? 'Turned off for your shop by HisabOKitab — contact support to use it.' : $module->description().($shop->moduleMode($module) === null ? ' Shown because it has records from before.' : '') }}</p>
                </div>
                @unless ($blocked)
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $visible ? 'true' : 'false' }}"
                        aria-label="{{ $visible ? 'Hide' : 'Show' }} {{ $module->label() }}"
                        wire:click="toggle('{{ $key }}')"
                        @class([
                            'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                            'bg-success' => $visible,
                            'bg-line-strong' => ! $visible,
                        ])
                    >
                        <span @class(['inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform', 'translate-x-6' => $visible, 'translate-x-1' => ! $visible])></span>
                    </button>
                @endunless
            </li>
        @endforeach
        @if ($modules === [] && ! $offersEnquiries)
            <li class="px-4 py-6 text-center text-sm text-ink-faint">Your kind of shop has every screen it uses already. Nothing here to switch.</li>
        @endif
        @if ($offersEnquiries)
            <li class="flex items-center justify-between gap-4 px-4 py-3" wire:key="optional-enquiries" data-optional-tool="enquiries">
                <div>
                    <p class="text-sm font-medium text-ink">Enquiries</p>
                    <p class="text-xs text-ink-faint">Off until you turn it on. Note who asked about a membership, when to call them back, and sell it on the bill when they join.</p>
                </div>
                <button
                    type="button"
                    role="switch"
                    aria-checked="{{ $shop->enquiries_enabled ? 'true' : 'false' }}"
                    aria-label="{{ $shop->enquiries_enabled ? 'Hide' : 'Show' }} Enquiries"
                    wire:click="toggleEnquiries"
                    @class([
                        'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                        'bg-success' => $shop->enquiries_enabled,
                        'bg-line-strong' => ! $shop->enquiries_enabled,
                    ])
                >
                    <span @class(['inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform', 'translate-x-6' => $shop->enquiries_enabled, 'translate-x-1' => ! $shop->enquiries_enabled])></span>
                </button>
            </li>
        @endif
    </ul>
</x-ui.card>
