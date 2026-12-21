<?php

use App\Actions\ShipperPayouts;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Models\Customer;
use App\Models\ShipperAccount;
use App\Models\ShopAccount;
use App\Services\ParcelListCsvService;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Paying one shipper: which parcels, what comes off and why, and where the money goes from. */
new #[Layout('layouts.app')] #[Title('Pay Shipper')] class extends Component
{
    use ChoosesPaymentSource;

    #[Locked]
    public int $customerId;
    /** @var list<string> */
    public array $parcels = [];
    public string $date = '';
    public string $reference = '';
    public string $note = '';

    public function mount(Customer $customer): void
    {
        $this->customerId = $customer->id;
        $this->parcels = ShipperPayouts::waiting($customer)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->date = BatchExpiry::today();
    }

    public function pay(): void
    {
        $this->resetErrorBag();

        try {
            $payout = ShipperPayouts::pay(Customer::findOrFail($this->customerId), $this->parcels, ['date' => $this->date, 'reference' => $this->reference, 'note' => $this->note], $this->paidFromParts(), Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->redirectRoute('cod.payout', $payout, navigate: true);
    }

    public function with(): array
    {
        $customer = Customer::findOrFail($this->customerId);
        $waiting = ShipperPayouts::waiting($customer);

        return [
            'customer' => $customer,
            'waiting' => $waiting,
            'all' => ShipperPayouts::quote($customer, $waiting)['lines'],
            'quote' => ShipperPayouts::quote($customer, $waiting->whereIn('id', array_map('intval', $this->parcels))),
            'takesCharges' => ShipperPayouts::takesCharges($customer),
            'payInto' => ShipperAccount::of($customer)->payout_details,
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

@php($rate = $quote['tax_rate'] !== null ? rtrim(rtrim(number_format($quote['tax_rate'], 2), '0'), '.').'%' : null)
<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('cod.index', ['tab' => 'shippers']) }}" back-label="COD Cash" :subtitle="$payInto ? 'Pay into '.$payInto : null">Pay {{ $customer->business_name ?: $customer->name }}</x-ui.page-header>
    </x-slot>

    @if ($waiting->isEmpty())
        <x-ui.empty-state title="Nothing to pay yet" description="Their COD shows here once the rider hands the cash in." />
    @else
        <form wire:submit="pay" class="grid items-start gap-4 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <x-ui.table :headers="['', 'Parcel', 'COD', ...($rate ? ['Tax '.$rate] : []), 'Charge']" data-pay-parcels>
                    @foreach ($waiting->take(ParcelListCsvService::PDF_ROWS) as $parcel)
                        @php($line = $all[$parcel->id])
                        <tr wire:key="pay-{{ $parcel->id }}">
                            <td class="px-4 py-2.5"><input type="checkbox" wire:model.live="parcels" value="{{ $parcel->id }}" aria-label="Pay for {{ $parcel->tracking_number }}" class="rounded border-line-strong text-link focus:ring-link"></td>
                            <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a><span class="block text-xs text-ink-faint">{{ $parcel->receiver_name }} · {{ $line['returned'] ? 'Returned' : 'Delivered' }} {{ ($parcel->delivered_at ?? $parcel->returned_at)?->timezone('Asia/Karachi')->format('d M') }}</span></td>
                            <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink">{{ $line['cod'] > 0 ? number_format($line['cod'], 2) : '—' }}</td>
                            @if ($rate)<td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink-muted">{{ $line['tax'] > 0 ? number_format($line['tax'], 2) : '—' }}</td>@endif
                            <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink-muted">{{ $line['charge'] > 0 ? number_format($line['charge'], 2) : '—' }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
                @if ($waiting->count() > ParcelListCsvService::PDF_ROWS)<p class="mt-2 text-sm text-ink-muted" data-more-parcels>The oldest {{ number_format(ParcelListCsvService::PDF_ROWS) }} are listed. The other {{ number_format($waiting->count() - ParcelListCsvService::PDF_ROWS) }} are in this payout too.</p>@endif
            </div>

            <x-ui.card title="Payout">
                <dl class="space-y-1.5 text-sm" data-payout-sums>
                    <div class="flex justify-between gap-3"><dt class="text-ink-muted">COD collected</dt><dd class="tabular-nums text-ink">Rs {{ number_format($quote['cod'], 2) }}</dd></div>
                    @if ($rate)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Tax withheld, {{ $rate }} of the COD</dt><dd class="tabular-nums text-ink">− Rs {{ number_format($quote['tax'], 2) }}</dd></div>@endif
                    @if ($takesCharges)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Your charges</dt><dd class="tabular-nums text-ink">− Rs {{ number_format($quote['charges'], 2) }}</dd></div>@endif
                    @if ($quote['sales_tax'] > 0)<div class="flex justify-between gap-3"><dt class="text-ink-muted">Sales tax on your charges</dt><dd class="tabular-nums text-ink">− Rs {{ number_format($quote['sales_tax'], 2) }}</dd></div>@endif
                    <div class="flex justify-between gap-3 border-t border-line pt-1.5 text-base font-bold"><dt class="text-ink">They get</dt><dd class="tabular-nums {{ $quote['net'] < 0 ? 'text-danger' : 'text-ink' }}" data-net>Rs {{ number_format($quote['net'], 2) }}</dd></div>
                </dl>
                @unless ($takesCharges)<p class="mt-2 text-xs text-ink-faint">Billed monthly, so your charges stay out of this.</p>@endunless
                <x-ui.error :messages="$errors->get('parcels')" class="mt-2" />

                <div class="mt-4 space-y-3">
                    <x-ui.field label="Paid from" name="paidFrom" for="payFrom"><select wire:model="paidFrom" id="payFrom" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link"><option value="cash">Cash in hand</option>@foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Date" name="date" for="payDate"><x-ui.input wire:model="date" id="payDate" type="date" /></x-ui.field>
                    <x-ui.field label="Reference" name="reference" for="payReference" help="Optional, like the transfer ID"><x-ui.input wire:model="reference" id="payReference" maxlength="60" /></x-ui.field>
                    <x-ui.field label="Note" name="note" for="payNote" help="Optional, printed on the statement"><x-ui.input wire:model="note" id="payNote" maxlength="255" /></x-ui.field>
                    <x-ui.button type="submit" class="w-full justify-center" data-pay>Record Payout</x-ui.button>
                </div>
            </x-ui.card>
        </form>
    @endif
</div>
