<?php

use App\Enums\RetailTool;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Settings › Shifts & loyalty (owner only, retail shops): whether cashiers
 * must open a shift before they sell (App\Actions\CashShifts), and the
 * loyalty points rules (App\Actions\LoyaltyPoints). Each part shows only
 * while the shop's plan includes its tool.
 */
new class extends Component
{
    use Toasts;

    public bool $shiftsRequired = false;
    public bool $loyaltyEnabled = false;
    public string $rupeesPerPoint = '';
    public string $pointValue = '';
    public string $minimumRedeem = '';
    public string $expiryDays = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->shiftsRequired = (bool) $shop->cash_shifts_required;
        $this->loyaltyEnabled = (bool) $shop->loyalty_enabled;
        $this->rupeesPerPoint = $shop->loyalty_rupees_per_point !== null ? (string) (0 + $shop->loyalty_rupees_per_point) : '100';
        $this->pointValue = $shop->loyalty_point_value !== null ? (string) (0 + $shop->loyalty_point_value) : '1';
        $this->minimumRedeem = (string) ($shop->loyalty_min_redeem ?: '');
        $this->expiryDays = $shop->loyalty_expiry_days ? (string) $shop->loyalty_expiry_days : '';
    }

    public function save(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $shop = Auth::user()->shop;
        $changes = [];

        if ($shop->usesTool(RetailTool::CashShifts)) {
            $changes['cash_shifts_required'] = $this->shiftsRequired;
        }

        if ($shop->usesTool(RetailTool::Loyalty)) {
            $this->validate([
                'rupeesPerPoint' => [$this->loyaltyEnabled ? 'required' : 'nullable', 'numeric', 'min:1', 'max:1000000'],
                'pointValue' => [$this->loyaltyEnabled ? 'required' : 'nullable', 'numeric', 'min:0.01', 'max:100000'],
                'minimumRedeem' => ['nullable', 'integer', 'min:0', 'max:1000000'],
                'expiryDays' => ['nullable', 'integer', 'min:1', 'max:3650'],
            ], [], ['rupeesPerPoint' => 'rupees per point', 'pointValue' => 'value of a point', 'minimumRedeem' => 'minimum', 'expiryDays' => 'expiry']);

            $changes += [
                'loyalty_enabled' => $this->loyaltyEnabled,
                'loyalty_rupees_per_point' => $this->rupeesPerPoint !== '' ? round((float) $this->rupeesPerPoint, 2) : null,
                'loyalty_point_value' => $this->pointValue !== '' ? round((float) $this->pointValue, 2) : null,
                'loyalty_min_redeem' => (int) ($this->minimumRedeem ?: 0),
                'loyalty_expiry_days' => $this->expiryDays !== '' ? (int) $this->expiryDays : null,
            ];
        }

        $shop->update($changes);
        $this->toastSuccess('Saved.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $perPoint = is_numeric($this->rupeesPerPoint) ? (float) $this->rupeesPerPoint : 0.0;
        $value = is_numeric($this->pointValue) ? (float) $this->pointValue : 0.0;

        return [
            'shiftsOn' => $shop->usesTool(RetailTool::CashShifts),
            'loyaltyOn' => $shop->usesTool(RetailTool::Loyalty),
            // What a customer gets back, as a share of what they spend.
            'giveBack' => $perPoint > 0 ? round($value / $perPoint * 100, 2) : null,
        ];
    }
}; ?>

<div class="max-w-2xl space-y-6" data-shifts-loyalty-settings>
    <form wire:submit="save" class="space-y-6">
        @if ($shiftsOn)
            <x-ui.card title="Cashier shifts" description="Each cashier opens a shift with the float in the drawer and closes it with a count, on My Shift.">
                <x-ui.checkbox wire:model="shiftsRequired" value="1" label="Cashiers must open a shift before they can make a sale" />
                <p class="mt-2 text-sm text-ink-faint">Off, the register only reminds them. Every shift and its difference is on Cash &amp; Balances › Shifts.</p>
            </x-ui.card>
        @endif

        @if ($loyaltyOn)
            <x-ui.card title="Loyalty points" description="Customers earn points on what they buy and spend them on a later bill.">
                <div class="space-y-5">
                    <x-ui.checkbox wire:model.live="loyaltyEnabled" value="1" label="Give loyalty points" />

                    @if ($loyaltyEnabled)
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-ui.field label="Rupees spent for 1 point" name="rupeesPerPoint" for="rupeesPerPoint" required>
                                <x-ui.input wire:model.live.debounce.400ms="rupeesPerPoint" id="rupeesPerPoint" type="number" min="1" step="0.01" />
                            </x-ui.field>
                            <x-ui.field label="1 point is worth (Rs)" name="pointValue" for="pointValue" required>
                                <x-ui.input wire:model.live.debounce.400ms="pointValue" id="pointValue" type="number" min="0.01" step="0.01" />
                            </x-ui.field>
                            <x-ui.field label="Fewest points used at a time" name="minimumRedeem" for="minimumRedeem" help="Optional">
                                <x-ui.input wire:model="minimumRedeem" id="minimumRedeem" type="number" min="0" step="1" />
                            </x-ui.field>
                            <x-ui.field label="Points expire after (days)" name="expiryDays" for="loyaltyExpiryDays" help="Blank: they never expire">
                                <x-ui.input wire:model="expiryDays" id="loyaltyExpiryDays" type="number" min="1" step="1" />
                            </x-ui.field>
                        </div>
                        @if ($giveBack !== null)
                            <p class="text-sm text-ink-muted" data-loyalty-give-back>Customers get back about {{ rtrim(rtrim(number_format($giveBack, 2), '0'), '.') }}% of what they spend.</p>
                        @endif
                        <p class="text-sm text-ink-faint">
                            Points are earned on what a customer pays for, not on what they pay with points, store credit or a trade-in.
                            A return or a cancelled sale takes its points back, as far as they haven't been used. Only named customers earn them.
                        </p>
                    @endif
                </div>
            </x-ui.card>
        @endif

        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</div>
