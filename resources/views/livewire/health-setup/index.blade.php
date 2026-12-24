<?php

use App\Enums\HealthTool;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Health Setup: doctors and departments, the tests on offer, panels and
 * insurers, wards and theatres, flat charges (hospitals), and who may see
 * records. Each tab is its own component (health-setup.*), shown only with
 * its tool.
 */
new #[Layout('layouts.app')] #[Title('Health Setup')] class extends Component
{
    #[Url(except: 'doctors')]
    public string $tab = 'doctors';

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $tabs = array_filter([
            'doctors' => 'Doctors',
            'tests' => $shop->usesTool(HealthTool::LabOrders) ? 'Tests' : null,
            'payers' => $shop->usesTool(HealthTool::PanelBilling) ? 'Panels & insurers' : null,
            'wards' => $shop->usesTool(HealthTool::Wards) || $shop->usesTool(HealthTool::Theatre) ? 'Wards & theatres' : null,
            'charges' => $shop->usesTool(HealthTool::Emergency) || $shop->usesTool(HealthTool::BloodBank) ? 'Charges' : null,
            'privacy' => Auth::user()->is_owner ? 'Privacy & alerts' : null,
        ]);

        return ['tabs' => $tabs, 'current' => array_key_exists($this->tab, $tabs) ? $this->tab : 'doctors'];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Doctors, tests, panels, wards and privacy">Health Setup</x-ui.page-header>
    </x-slot>

    <nav class="-mt-2 mb-6 flex gap-1 overflow-x-auto border-b border-line" aria-label="Setup">
        @foreach ($tabs as $key => $label)
            <button type="button" wire:click="$set('tab', '{{ $key }}')" @class(['relative shrink-0 whitespace-nowrap px-3.5 pb-3 pt-2 text-sm font-semibold',
                'text-on-primary-soft after:absolute after:inset-x-2 after:-bottom-px after:h-0.5 after:rounded-full after:bg-primary' => $current === $key,
                'text-ink-faint hover:text-ink' => $current !== $key]) data-setup-tab="{{ $key }}">{{ $label }}</button>
        @endforeach
    </nav>

    @switch($current)
        @case('tests') <livewire:health-setup.tests key="tests" /> @break
        @case('payers') <livewire:health-setup.payers key="payers" /> @break
        @case('wards') <livewire:health-setup.wards key="wards" /> @break
        @case('charges') <livewire:health-setup.charges key="charges" /> @break
        @case('privacy') <livewire:health-setup.privacy key="privacy" /> @break
        @default <livewire:health-setup.doctors key="doctors" />
    @endswitch
</div>
