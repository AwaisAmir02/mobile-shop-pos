<?php

use App\Actions\SalesTaxSettings;
use App\Enums\Province;
use App\Fiscal\TaxRules;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * Settings > Sales tax (owner only): the shop's own rates, added to its
 * bills (App\Support\SalesTax), and the NTN and STRN printed on its
 * invoices, and the province the shop is in. A food business sets its
 * rates on Food Setup instead.
 */
new class extends Component
{
    use Toasts;

    public bool $enabled = false;
    public string $rate = '';
    public bool $separateCardRate = false;
    public string $cardRate = '';
    public bool $inclusive = false;
    public string $authority = '';
    public string $ntn = '';
    public string $strn = '';
    public string $province = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->enabled = (bool) $shop->sales_tax_enabled;
        $this->rate = (float) $shop->sales_tax_rate > 0 ? (string) (0 + $shop->sales_tax_rate) : '';
        $this->separateCardRate = (float) $shop->sales_tax_card_rate !== (float) $shop->sales_tax_rate;
        $this->cardRate = $this->separateCardRate ? (string) (0 + $shop->sales_tax_card_rate) : '';
        $this->inclusive = (bool) $shop->sales_tax_inclusive;
        $this->authority = (string) $shop->sales_tax_authority;
        $this->ntn = (string) $shop->ntn;
        $this->strn = (string) $shop->strn;
        $this->province = (string) $shop->province?->value;
    }

    public function save(): void
    {
        abort_unless(Auth::user()->is_owner, 403);
        $this->resetErrorBag();

        try {
            SalesTaxSettings::save(Auth::user()->shop, [
                'enabled' => $this->enabled,
                'rate' => $this->rate,
                'card_rate' => $this->separateCardRate ? $this->cardRate : null,
                'inclusive' => $this->inclusive,
                'authority' => $this->authority,
            ], $this->ntn, $this->strn, $this->province);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess('Sales tax settings saved.');
    }
}; ?>

<div class="max-w-2xl space-y-6" data-sales-tax-settings>
    <x-ui.card title="Sales tax" description="Your own sales tax rate, added to every bill and shown on your invoices.">
        <form wire:submit="save" class="space-y-5">
            <x-ui.checkbox wire:model.live="enabled" value="1" label="Add sales tax to bills" />

            @if ($enabled)
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Rate %" name="taxRate" for="salesTaxRate"><x-ui.input wire:model="rate" id="salesTaxRate" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                    <x-ui.field label="Label on the bill" name="authority" for="salesTaxAuthority" help="Optional, e.g. your tax office"><x-ui.input wire:model="authority" id="salesTaxAuthority" /></x-ui.field>
                </div>
                <x-ui.checkbox wire:model.live="separateCardRate" value="1" label="A different rate when paid by card or wallet" />
                @if ($separateCardRate)
                    <x-ui.field label="Card / wallet rate %" name="taxCardRate" for="salesTaxCardRate" class="sm:max-w-xs"><x-ui.input wire:model="cardRate" id="salesTaxCardRate" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                @endif
                <x-ui.checkbox wire:model="inclusive" value="1" label="My prices already include the tax" />
            @endif

            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Your NTN" name="ntn" for="shopNtn" help="Printed on your invoices"><x-ui.input wire:model="ntn" id="shopNtn" maxlength="30" /></x-ui.field>
                <x-ui.field label="Your STRN" name="strn" for="shopStrn" help="Sales tax registration number"><x-ui.input wire:model="strn" id="shopStrn" maxlength="30" /></x-ui.field>
                <x-ui.field label="Province" name="province" for="shopProvince" help="Where the shop is registered">
                    <div wire:key="sel-province-{{ $province }}">
                        <x-ui.select wire:model="province" id="shopProvince">
                            <option value="">Not set</option>
                            @foreach (Province::cases() as $p)
                                <option value="{{ $p->value }}">{{ $p->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>

            <p class="text-sm text-ink-faint" data-tax-disclaimer>These are your own rates: HisabOKitab works out the tax on each bill with them and shows it on the invoice.
                Each taxed bill gets the next sales tax invoice number (STI-), and Reports has the sales tax register to file from. Keep filing your returns the way you do now.</p>
            @if (Auth::user()->hasAccessTo('settings-integrations') && TaxRules::offeredTo(Auth::user()))
                <p class="text-sm text-ink-faint" data-tax-connect-link>To send each bill to FBR, PRA, SRB or KPRA and print their number and QR code on it, connect in
                    <a href="{{ route('settings.index', ['tab' => 'integrations', 'section' => 'tax']) }}" wire:navigate class="text-link hover:underline">Integrations &rsaquo; Tax authorities</a>.
                    Until you do, nothing is sent anywhere.</p>
            @endif

            <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.card>
</div>
