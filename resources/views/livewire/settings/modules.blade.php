<?php

use App\Enums\CourierTool;
use App\Enums\SharedTool;
use App\Enums\TypeModule;
use App\Livewire\Concerns\Toasts;
use App\Models\Shop;
use App\Support\PlanCatalogue;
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
        abort_unless(in_array(SharedTool::Enquiries, $shop->optionalSharedTools(), true), 404);

        $shop->forceFill(['enquiries_enabled' => ! $shop->enquiries_enabled])->save();
        $this->toastSuccess($shop->enquiries_enabled ? 'Enquiries is now in your menu.' : 'Enquiries hidden from your menu. Nothing written in it is deleted.');
    }

    /** A local courier's shipper login and booking API (BusinessCategory::optionalCourierTools), while its plan includes them. */
    public function toggleCourierTool(string $tool): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $shop = Auth::user()->shop;
        $tool = CourierTool::tryFrom($tool);
        abort_unless($tool !== null && in_array($tool, $shop->business_category?->optionalCourierTools() ?? [], true), 404);
        $on = ! $shop->{$tool->switchColumn()};
        abort_if($on && ! $shop->planAllowsRow(PlanCatalogue::toolKey($tool)), 403);

        $shop->forceFill([$tool->switchColumn() => $on])->save();
        $this->toastSuccess($on ? 'Switched on. Set it up on each shipper\'s page under Shippers.' : 'Switched off. '.($tool === CourierTool::ShipperPortal ? 'Shippers can\'t sign in' : 'Their keys stop working').' until you turn it on again.');
    }

    /** @return list<array{click: string, key: string, label: string, text: string, on: bool, allowed: bool}> tools off until the shop turns them on */
    protected function optionalTools(Shop $shop): array
    {
        $rows = in_array(SharedTool::Enquiries, $shop->optionalSharedTools(), true)
            ? [['click' => 'toggleEnquiries', 'key' => 'enquiries', 'label' => 'Enquiries', 'text' => 'Note who asked about a membership, when to call them back, and sell it on the bill when they join.', 'on' => (bool) $shop->enquiries_enabled, 'allowed' => true]]
            : [];

        foreach ($shop->business_category?->optionalCourierTools() ?? [] as $tool) {
            [$label, $text] = $tool === CourierTool::ShipperPortal
                ? ['Shipper Login', 'Shippers sign in at your own link to follow their parcels and see their COD, payouts and invoices. They can\'t book from it.']
                : ['Shipper Booking API', 'A shipper\'s website, or an online seller on HisabOKitab, books parcels with you using a key you give them.'];
            $rows[] = ['click' => "toggleCourierTool('{$tool->value}')", 'key' => $tool->value, 'label' => $label, 'text' => $text, 'on' => (bool) $shop->{$tool->switchColumn()}, 'allowed' => $shop->planAllowsRow(PlanCatalogue::toolKey($tool))];
        }

        return $rows;
    }

    public function with(): array
    {
        $shop = Auth::user()->shop->fresh();

        return [
            'modules' => $shop->switchableModules(),
            'shop' => $shop,
            'optionalTools' => $this->optionalTools($shop),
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
        @if ($modules === [] && $optionalTools === [])
            <li class="px-4 py-6 text-center text-sm text-ink-faint">Your kind of shop has every screen it uses already. Nothing here to switch.</li>
        @endif
        @foreach ($optionalTools as $row)
            <li class="flex items-center justify-between gap-4 px-4 py-3" wire:key="optional-{{ $row['key'] }}" data-optional-tool="{{ $row['key'] }}">
                <div>
                    <p class="text-sm font-medium text-ink">{{ $row['label'] }}</p>
                    <p class="text-xs text-ink-faint">{{ $row['allowed'] ? 'Off until you turn it on.' : 'Not on your plan.' }} {{ $row['text'] }}</p>
                </div>
                @if ($row['allowed'] || $row['on'])
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $row['on'] ? 'true' : 'false' }}"
                        aria-label="{{ $row['on'] ? 'Hide' : 'Show' }} {{ $row['label'] }}"
                        wire:click="{{ $row['click'] }}"
                        @class([
                            'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors',
                            'bg-success' => $row['on'],
                            'bg-line-strong' => ! $row['on'],
                        ])
                    >
                        <span @class(['inline-block h-4 w-4 transform rounded-full bg-surface shadow transition-transform', 'translate-x-6' => $row['on'], 'translate-x-1' => ! $row['on']])></span>
                    </button>
                @endif
            </li>
        @endforeach
    </ul>
</x-ui.card>
