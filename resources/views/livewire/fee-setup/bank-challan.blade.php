<?php

use App\Actions\FeeChallans;
use App\Livewire\Concerns\Toasts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * On Fee Setup: the bank account families pay fees into, and the 1Bill prefix
 * if the school's bank gave one. With either set, every voucher prints a
 * challan number and the account.
 */
new class extends Component
{
    use Toasts;

    public string $bankName = '';
    public string $accountTitle = '';
    public string $accountNo = '';
    public string $prefix = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->bankName = (string) $shop->fee_bank_name;
        $this->accountTitle = (string) $shop->fee_bank_account_title;
        $this->accountNo = (string) $shop->fee_bank_account_no;
        $this->prefix = (string) $shop->fee_challan_prefix;
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $keys = ['fee_bank_name' => 'bankName', 'fee_bank_account_title' => 'accountTitle', 'fee_bank_account_no' => 'accountNo', 'fee_challan_prefix' => 'prefix'];
        try {
            FeeChallans::saveSettings(Auth::user()->shop, array_combine(array_keys($keys), [$this->bankName, $this->accountTitle, $this->accountNo, $this->prefix]));
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$keys[$k] ?? $k => $m])->all());

            return;
        }
        $this->toastSuccess(FeeChallans::enabled(Auth::user()->shop->fresh()) ? 'Saved. Vouchers now print a challan number.' : 'Saved. Vouchers print no bank challan.');
    }
}; ?>

<div>
    <x-ui.card>
        <form wire:submit="save" class="space-y-3" data-fee-bank-challan>
            <h2 class="text-base font-bold text-ink">Bank challan</h2>
            <p class="text-xs text-ink-faint">Families pay at the bank with the voucher's challan number. Mark the payment received on the family's page when the bank confirms it.</p>
            <x-ui.field label="Bank" name="bankName" for="feeBank"><x-ui.input wire:model="bankName" id="feeBank" maxlength="80" placeholder="e.g. Meezan Bank, Gulberg branch" /></x-ui.field>
            <x-ui.field label="Account title" name="accountTitle" for="feeAccountTitle"><x-ui.input wire:model="accountTitle" id="feeAccountTitle" maxlength="100" /></x-ui.field>
            <x-ui.field label="Account no. or IBAN" name="accountNo" for="feeAccountNo"><x-ui.input wire:model="accountNo" id="feeAccountNo" maxlength="40" /></x-ui.field>
            <x-ui.field label="1Bill prefix" name="prefix" for="feePrefix"
                help="Only if your bank registered the school for 1Bill and gave you a prefix. Digits only. Numbers already printed keep their old prefix.">
                <x-ui.input wire:model="prefix" id="feePrefix" inputmode="numeric" maxlength="10" />
            </x-ui.field>
            <x-ui.button type="submit" size="sm">Save</x-ui.button>
        </form>
    </x-ui.card>
</div>
