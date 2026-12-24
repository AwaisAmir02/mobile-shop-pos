<?php

use App\Actions\ShipperAccounts;
use App\Actions\ShipperPayouts;
use App\Enums\CourierTool;
use App\Enums\ShipperBilling;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\ShipperAccount;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * A shipper's page for a courier (embedded in customers.show): how they pay,
 * their own rate card, whether receivers confirm with a code, and where their
 * payouts go. Seen by whoever sees the shipper; changed by whoever has
 * Courier Setup, since it is what they are charged.
 */
new class extends Component
{
    use Toasts;

    public int $customerId;
    public string $billing = 'cod';
    public string $rateCardId = '';
    public bool $otpRequired = false;
    public bool $codeReplacesPhoto = false;
    public string $pickupAddress = '';
    public string $payoutDetails = '';
    public string $branchId = '';

    public function mount(int $customerId): void
    {
        $customer = Customer::findOrFail($customerId);
        $account = ShipperAccount::of($customer);
        $this->customerId = $customer->id;
        $this->billing = $account->billing->value;
        $this->rateCardId = (string) $account->rate_card_id;
        $this->otpRequired = $account->otp_required;
        $this->codeReplacesPhoto = $account->code_replaces_photo;
        $this->pickupAddress = (string) $account->pickup_address;
        $this->payoutDetails = (string) $account->payout_details;
        $this->branchId = (string) $account->branch_id;
    }

    public function save(): void
    {
        abort_unless(Auth::user()->hasAccessTo('parcel-setup'), 403);
        $this->resetErrorBag();

        try {
            ShipperAccounts::save(Customer::findOrFail($this->customerId), ['billing' => $this->billing, 'rate_card_id' => $this->rateCardId, 'otp_required' => $this->otpRequired,
                'code_replaces_photo' => $this->codeReplacesPhoto, 'pickup_address' => $this->pickupAddress, 'payout_details' => $this->payoutDetails, 'branch_id' => $this->branchId]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(\Illuminate\Support\Str::camel($key), $messages[0]);
            }

            return;
        }

        $this->toastSuccess('Courier terms saved.');
    }

    protected function paysCod(): bool
    {
        return Auth::user()->hasAccessTo('cod-cash') && Auth::user()->shop->usesTool(CourierTool::Cod) && CourierNetwork::atHeadOffice(Auth::user()->shop_id);
    }

    public function with(): array
    {
        return [
            'cards' => RateCard::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'is_default']),
            'branches' => CourierNetwork::usedBy(Auth::user()->shop) ? BranchContext::current()->branchesFor(Auth::user()->shop_id) : collect(),
            'canEdit' => Auth::user()->hasAccessTo('parcel-setup'),
            'codReady' => $this->paysCod() ? round((float) Consignment::withoutGlobalScopes()->where('customer_id', $this->customerId)->where('status', 'delivered')->whereIn('cod_deposit_id', ShipperPayouts::arrived(Auth::user()->shop_id))->whereNull('shipper_payout_id')->sum('cod_amount'), 2) : 0.0,
            'parcelCount' => Consignment::query()->where('customer_id', $this->customerId)->count(),
        ];
    }
}; ?>

<x-ui.card title="Courier Terms" class="mb-6" data-courier-terms>
    <x-slot name="actions">
        @if ($codReady > 0)<a href="{{ route('cod.pay', $customerId) }}" wire:navigate class="mr-4 text-sm font-semibold text-link">Pay COD Rs {{ number_format($codReady) }}</a>@endif
        <a href="{{ route('parcels.index', ['shipper' => $customerId, 'status' => 'all']) }}" wire:navigate class="text-sm font-semibold text-link">{{ number_format($parcelCount) }} {{ $parcelCount === 1 ? 'parcel' : 'parcels' }}</a>
    </x-slot>
    <form wire:submit="save">
        <fieldset @disabled(! $canEdit) class="space-y-4">
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Your charges are" name="billing" for="shipperBilling">
                    <select wire:model="billing" id="shipperBilling" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        @foreach (ShipperBilling::cases() as $case)<option value="{{ $case->value }}">{{ $case->label() }}</option>@endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Rate card" name="rateCardId" for="shipperCard">
                    <select wire:model="rateCardId" id="shipperCard" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Your default card</option>
                        @foreach ($cards as $card)<option value="{{ $card->id }}">{{ $card->name }}{{ $card->is_default ? ' (default)' : '' }}</option>@endforeach
                    </select>
                </x-ui.field>
                @if ($branches->isNotEmpty())
                    <x-ui.field label="Branch that looks after them" name="branchId" for="shipperBranch">
                        <select wire:model="branchId" id="shipperBranch" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">Head office</option>
                            @foreach ($branches->where('is_main', false) as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </select>
                    </x-ui.field>
                @endif
                <x-ui.field label="Pickup address" name="pickupAddress" for="shipperPickup" help="Optional"><x-ui.input wire:model="pickupAddress" id="shipperPickup" /></x-ui.field>
                <x-ui.field label="Pay them into" name="payoutDetails" for="shipperPayout" help="Optional: bank or wallet, printed on their statement"><x-ui.input wire:model="payoutDetails" id="shipperPayout" /></x-ui.field>
            </div>
            <x-ui.checkbox wire:model="otpRequired" value="1" label="Receivers confirm with a code sent to their phone before the rider can mark it delivered" />
            <x-ui.error :messages="$errors->get('otpRequired')" />
            <div x-show="$wire.otpRequired" x-cloak class="ml-6">
                <x-ui.checkbox wire:model="codeReplacesPhoto" value="1" label="The code is proof enough: riders needn't take a photo" />
            </div>
            @if ($canEdit)<x-ui.button type="submit" size="sm">Save Terms</x-ui.button>@endif
        </fieldset>
    </form>
</x-ui.card>
