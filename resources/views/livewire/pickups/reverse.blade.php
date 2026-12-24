<?php

use App\Actions\ReversePickups;
use App\Livewire\Concerns\Toasts;
use App\Models\CourierCity;
use App\Models\CourierRider;
use App\Models\Customer;
use App\Models\ShipperAccount;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** Reverse pickup, on Pickups: a buyer's return collected from their door and booked back to the shipper in one step. */
new class extends Component
{
    use Toasts;

    /** @var array<string, string> */
    public array $form = [];

    public function mount(): void
    {
        $this->form = $this->blank();
    }

    protected function blank(): array
    {
        return [
            'customer_id' => '', 'buyer_name' => '', 'buyer_phone' => '', 'buyer_address' => '', 'pickup_date' => BatchExpiry::today(), 'time_window' => '',
            'courier_rider_id' => '', 'city_id' => '', 'deliver_to' => '', 'weight_kg' => '', 'pieces' => '1', 'contents' => '', 'reference' => '',
        ];
    }

    protected function allowed(): bool
    {
        $user = Auth::user();

        return $user->hasAccessTo('parcel-dispatch') && $user->hasAccessTo('parcels');
    }

    /** Where it goes back to: the shipper's saved pickup address, unless something is typed already. */
    public function updatedFormCustomerId(string $value): void
    {
        $customer = $value === '' ? null : Customer::find((int) $value);

        if ($customer !== null && $this->form['deliver_to'] === '') {
            $this->form['deliver_to'] = (string) ShipperAccount::of($customer)->pickup_address;
        }
    }

    public function open(): void
    {
        abort_unless($this->allowed(), 403);
        $this->form = $this->blank();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'reverse-pickup');
    }

    public function save(): void
    {
        abort_unless($this->allowed(), 403);
        $this->resetErrorBag();

        try {
            $parcel = ReversePickups::book(Auth::user()->shop, $this->form, Auth::id());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }

            return;
        }

        $this->toastSuccess('Reverse pickup booked: '.$parcel->tracking_number.'.');
        $this->redirectRoute('parcels.show', $parcel, navigate: true);
    }

    public function with(): array
    {
        return [
            'allowed' => $this->allowed(),
            'shippers' => Customer::query()->orderBy('name')->get(['id', 'name', 'business_name', 'phone']),
            'cities' => CourierCity::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'riders' => CourierRider::query()->where('is_active', true)->with('employee')->get()->sortBy(fn ($rider) => mb_strtolower($rider->name())),
        ];
    }
}; ?>

@php($selectClass = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
<div>
    @if ($allowed)
        <x-ui.button variant="secondary" wire:click="open" data-reverse-pickup>Reverse Pickup</x-ui.button>

        <x-ui.modal name="reverse-pickup" max-width="2xl">
            <form wire:submit="save" class="space-y-4 p-6">
                <div>
                    <h2 class="text-lg font-bold text-ink">Reverse pickup</h2>
                    <p
                        class="text-sm text-ink-muted">A buyer sends something back. The rider collects it from them and it is delivered to the shipper,
                        charged on the shipper's rate card. No cash is collected.</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Shipper it goes back to" name="form.customer_id" for="reverseShipper">
                        <select wire:model.live="form.customer_id" id="reverseShipper" class="{{ $selectClass }}"><option
                            value="">Choose…</option>@foreach ($shippers as $option)<option
                            value="{{ $option->id }}">{{ $option->business_name ?: $option->name }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>@endforeach</select>
                    </x-ui.field>
                    <x-ui.field label="Order no." name="form.reference" for="reverseReference" help="Optional: the shipper's own"><x-ui.input wire:model="form.reference"
                        id="reverseReference" /></x-ui.field>
                </div>

                <fieldset class="grid gap-3 sm:grid-cols-2"><legend class="mb-2 text-sm font-semibold text-ink">Collect from the buyer</legend>
                    <x-ui.field label="Buyer" name="form.buyer_name" for="reverseBuyer"><x-ui.input wire:model="form.buyer_name" id="reverseBuyer" /></x-ui.field>
                    <x-ui.field label="Buyer's phone" name="form.buyer_phone" for="reverseBuyerPhone"><x-ui.input wire:model="form.buyer_phone" id="reverseBuyerPhone"
                        type="tel" placeholder="03xx xxxxxxx" /></x-ui.field>
                    <x-ui.field label="Buyer's address" name="form.buyer_address" for="reverseBuyerAddress" class="sm:col-span-2"><x-ui.input
                        wire:model="form.buyer_address" id="reverseBuyerAddress" /></x-ui.field>
                    <x-ui.field label="Day" name="form.pickup_date" for="reverseDate"><x-ui.input wire:model="form.pickup_date" id="reverseDate" type="date" /></x-ui.field>
                    <x-ui.field label="Time" name="form.time_window" for="reverseTime" help="Optional, like 2 to 5 pm"><x-ui.input wire:model="form.time_window" id="reverseTime" /></x-ui.field>
                    <x-ui.field label="Rider" name="form.courier_rider_id" for="reverseRider">
                        <select wire:model="form.courier_rider_id" id="reverseRider" class="{{ $selectClass }}"><option
                            value="">Decide later</option>@foreach ($riders as $rider)<option value="{{ $rider->id }}">{{ $rider->name() }}</option>@endforeach</select>
                    </x-ui.field>
                </fieldset>

                <fieldset class="grid gap-3 sm:grid-cols-2"><legend class="mb-2 text-sm font-semibold text-ink">Deliver to the shipper</legend>
                    <x-ui.field label="Shipper's address" name="form.deliver_to" for="reverseDeliverTo" help="Their saved pickup address"
                        class="sm:col-span-2"><x-ui.input wire:model="form.deliver_to" id="reverseDeliverTo" /></x-ui.field>
                    <x-ui.field label="Shipper's city or area" name="form.city_id" for="reverseCity">
                        <select wire:model="form.city_id" id="reverseCity" class="{{ $selectClass }}"><option
                            value="">Choose…</option>@foreach ($cities as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select>
                    </x-ui.field>
                    <x-ui.field label="Weight (kg)" name="form.weight_kg" for="reverseWeight"><x-ui.input wire:model="form.weight_kg" id="reverseWeight" type="number"
                        min="0" step="0.001" /></x-ui.field>
                    <x-ui.field label="Pieces" name="form.pieces" for="reversePieces"><x-ui.input wire:model="form.pieces" id="reversePieces" type="number" min="1" max="999" /></x-ui.field>
                    <x-ui.field label="Contents" name="form.contents" for="reverseContents" help="Optional"><x-ui.input wire:model="form.contents" id="reverseContents" /></x-ui.field>
                </fieldset>

                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary"
                    x-on:click="$dispatch('close-modal', { name: 'reverse-pickup' })">Back</x-ui.button><x-ui.button type="submit">Book Reverse Pickup</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
