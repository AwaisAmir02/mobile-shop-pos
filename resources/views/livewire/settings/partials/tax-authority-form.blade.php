{{-- The credentials form of one authority (tax-authority-card). Secrets are never filled back in. --}}
<form wire:submit="save" class="mt-4 space-y-4 rounded-xl border border-line bg-surface-sunken/50 p-4" data-tax-form="{{ $authority->value }}">
    <p class="text-sm text-ink-muted">{{ $howTo }}</p>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        @foreach ($provider->credentialFields() as $field)
            <x-ui.field :label="$field['label']" name="fields.{{ $field['key'] }}" for="tax-{{ $field['key'] }}"
                :help="$field['secret'] && $connection?->credential($field['key']) ? $field['help'].' Leave blank to keep the saved one.' : $field['help']">
                @if ($field['secret'])
                    <x-ui.password-input wire:model="fields.{{ $field['key'] }}" id="tax-{{ $field['key'] }}" autocomplete="off" />
                @else
                    <x-ui.input wire:model="fields.{{ $field['key'] }}" id="tax-{{ $field['key'] }}" autocomplete="off" :inputmode="($field['numeric'] ?? false) ? 'numeric' : null" />
                @endif
            </x-ui.field>
        @endforeach

        @if ($provider->hasSandbox())
            <x-ui.field label="Send to" name="environment" for="tax-environment" help="The sandbox is for testing: its numbers are not real fiscal invoices.">
                <x-ui.select wire:model="environment" id="tax-environment">
                    @foreach (\App\Enums\FiscalEnvironment::cases() as $env)
                        <option value="{{ $env->value }}">{{ $env->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        @endif

        @if ($authority === \App\Enums\TaxAuthority::Fbr)
            <x-ui.field label="Business activity" name="activity" for="tax-activity" help="As in your FBR sales tax profile.">
                <x-ui.select wire:model.live="activity" id="tax-activity">
                    @foreach (\App\Enums\FbrActivity::cases() as $option)
                        <option value="{{ $option->value }}">{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="Sector" name="sector" for="tax-sector">
                <x-ui.select wire:model.live="sector" id="tax-sector">
                    @foreach (\App\Enums\FbrSector::cases() as $option)
                        <option value="{{ $option->value }}">{{ $option->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        @endif
    </div>

    @if ($authority === \App\Enums\TaxAuthority::Fbr)
        <p class="text-sm text-ink-muted" data-fbr-scenarios>Sandbox scenarios PRAL lists for this activity and sector: <span class="font-mono text-ink">{{ implode(', ', $scenarios) }}</span>.
            Your bills in the sandbox are sent under the scenario that fits each one; PRAL confirms which you must pass.</p>
    @endif

    <div class="flex gap-2">
        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save</x-ui.button>
        <x-ui.button type="button" variant="secondary" wire:click="cancelEdit">Cancel</x-ui.button>
    </div>
</form>
