{{-- One authority on Settings › Integrations › Tax authorities: its status, suggested rates and credentials form. Needs $authority, $connection, $rate. --}}
@php
    $provider = \App\Fiscal\TaxRules::provider($authority);
    [$title, $about, $howTo] = match ($authority) {
        \App\Enums\TaxAuthority::Fbr => ['FBR: Digital Invoicing', 'Sales tax on goods, in any province.',
            'Paste the security token PRAL issued for your NTN. Use the sandbox token until you have passed FBR\'s test scenarios, then the production token.'],
        \App\Enums\TaxAuthority::Pra => ['PRA: Punjab e-IMS', 'Sales tax on services in Punjab, restaurants included.',
            'Register each counter as a POS at reg.pra.punjab.gov.pk (Registration > POS Client Registration). PRA gives it a POS ID, and its token is on the POS Details tab. For the sandbox, make a test POS ID there.'],
        \App\Enums\TaxAuthority::Srb => ['SRB: Sindh POS', 'Sales tax on services in Sindh: restaurants, hotels, salons and clinics.',
            'Register your POS on the SRB POS portal. SRB gives you the POS ID and a POS user and password. Enter your business name exactly as SRB has it.'],
        default => ['KPRA: RIMS', 'Sales tax on services in Khyber Pakhtunkhwa, mainly restaurants and hotels.',
            'Register at posregistration.kpra.gov.pk. Once KPRA approves, open My Business, add your restaurant and download its POS ID and key. KPRA has no separate test system: a test POS ID and key from its API test page send to the same place.'],
    };
@endphp
<x-ui.card wire:key="tax-{{ $authority->value }}" data-tax-authority="{{ $authority->value }}">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <p class="font-semibold text-ink">{{ $title }}
                @if ($reportsTo === $authority)<x-ui.badge variant="info">Your bills go here</x-ui.badge>@endif
            </p>
            <p class="text-sm text-ink-faint">{{ $about }}</p>
            @if ($connection)
                <p class="mt-1 text-sm text-ink-muted" data-tax-status>
                    {{ $connection->environment()->label() }} ·
                    {{ $connection->verified_at ? 'Confirmed '.$connection->verified_at->diffForHumans() : 'Not confirmed yet: the first bill it accepts confirms it' }}
                </p>
                @if ($connection->last_error)
                    <p class="mt-1 text-sm text-danger">{{ $connection->last_error }}</p>
                @endif
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($connection)
                <x-ui.badge :variant="$connection->status === \App\Enums\ConnectionStatus::Error ? 'danger' : 'success'">{{ $connection->status === \App\Enums\ConnectionStatus::Error ? 'Check credentials' : 'Connected' }}</x-ui.badge>
                @if ($editing !== $authority->value)
                    @if ($authority === \App\Enums\TaxAuthority::Fbr)
                        <x-ui.button size="sm" variant="secondary" wire:click="checkFbr" wire:loading.attr="disabled" wire:target="checkFbr" data-check-fbr>Check with FBR</x-ui.button>
                    @endif
                    <x-ui.button size="sm" variant="secondary" wire:click="edit('{{ $authority->value }}')">Change</x-ui.button>
                    <x-ui.button size="sm" variant="secondary" wire:click="disconnect('{{ $authority->value }}')"
                        confirm="Disconnect {{ $authority->label() }}? Its credentials are removed and new bills aren't sent. Bills already reported keep their numbers.">Disconnect</x-ui.button>
                @endif
            @elseif ($editing !== $authority->value)
                <x-ui.button size="sm" wire:click="edit('{{ $authority->value }}')" data-connect="{{ $authority->value }}">Connect</x-ui.button>
            @endif
        </div>
    </div>

    @if ($authority === \App\Enums\TaxAuthority::Fbr)
        <div class="mt-3 rounded-xl border border-line bg-surface-sunken/50 p-3 text-sm text-ink-muted" data-fbr-integrator-note>
            <p class="font-medium text-ink">We can't connect you to FBR ourselves.</p>
            <p class="mt-1">FBR's rules (Sales Tax General Order 46/2026) let PRAL give the security token only to the licensed integrator you appoint, never to a software company like us.
                Ask PRAL, which acts as a licensed integrator for free, or a licensed integrator of your choice, to register you for digital invoicing.
                They give you a sandbox token first, and a production token once you pass FBR's test scenarios. Paste the token they give you here.</p>
            <p class="mt-1">Each product you sell needs its HS code, and its FBR sale type when it isn't sold at the standard rate: set both on the product.</p>
        </div>
    @endif

    @if ($rate && $reportsTo === $authority)
        <div class="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm" data-suggested-rates="{{ $authority->value }}">
            <div class="min-w-0 text-ink-muted">
                <p>Suggested: <span class="font-semibold text-ink">{{ rtrim(rtrim(number_format($rate['rate'], 2), '0'), '.') }}%</span>@if ($rate['card_rate'] != $rate['rate']),
                    <span class="font-semibold text-ink">{{ rtrim(rtrim(number_format($rate['card_rate'], 2), '0'), '.') }}%</span> by card, wallet or QR @endif
                    · yours now: {{ $shop->sales_tax_enabled ? rtrim(rtrim(number_format((float) $shop->sales_tax_rate, 2), '0'), '.').'%' : 'off' }}</p>
                <p class="text-ink-faint">{{ $rate['basis'] }} Check with your accountant: the rates change with each year's Finance Act.</p>
            </div>
            <x-ui.button size="sm" variant="secondary" wire:click="useRates('{{ $authority->value }}')"
                confirm="Set your sales tax to the suggested {{ $authority->label() }} rates? You can change them any time.">Use these rates</x-ui.button>
        </div>
    @endif

    @if ($authority === \App\Enums\TaxAuthority::Kpra && $shop->isFood())
        <div class="mt-3 max-w-sm">
            <x-ui.field label="Kind of food business" name="restaurantType" for="restaurantType" help="KP taxes each kind at its own rate.">
                <x-ui.select wire:model.live="restaurantType" id="restaurantType">
                    @foreach (\App\Enums\KpRestaurantType::cases() as $type)
                        <option value="{{ $type->value }}">{{ $type->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        </div>
    @endif

    @if ($editing === $authority->value)
        @include('livewire.settings.partials.tax-authority-form')
    @endif
</x-ui.card>
