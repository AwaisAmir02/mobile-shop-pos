<?php

use App\Actions\Consignments;
use App\Actions\ShipperAccounts;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\Customer;
use App\Models\RateCard;
use App\Models\ShipperAccount;
use App\Support\ReceiverRisk;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Book Parcel, and changing one that hasn't gone out: the charge is worked out as it's typed. */
new #[Layout('layouts.app')] #[Title('Book Parcel')] class extends Component
{
    use PicksPaymentMethod, Toasts;

    private const EMPTY = [
        'customer_id' => '', 'sender_name' => '', 'sender_phone' => '', 'receiver_name' => '', 'receiver_phone' => '', 'receiver_address' => '', 'city_id' => '',
        'reference' => '', 'contents' => '', 'pieces' => '1', 'weight_kg' => '', 'length_cm' => '', 'width_cm' => '', 'height_cm' => '', 'cod_amount' => '', 'special_instructions' => '',
    ];

    public ?int $parcelId = null;
    public bool $walkIn = false;
    /** @var array<string, string> */
    public array $form = self::EMPTY;
    public ?int $lastBookedId = null;
    /** New bookings only: the receiver gives the rider a code. Starts from the shipper's terms. */
    public bool $askCode = false;

    public function mount(?Consignment $parcel = null): void
    {
        $this->paymentMethod = 'cash';

        if ($parcel?->exists) {
            abort_unless($parcel->isStillOurs(), 404);
            $this->parcelId = $parcel->id;
            $this->walkIn = $parcel->isWalkIn();
            $plain = fn ($value) => $value === null ? '' : (string) (0 + $value);

            $this->form = [
                'customer_id' => (string) $parcel->customer_id, 'sender_name' => $parcel->sender_name, 'sender_phone' => (string) $parcel->sender_phone,
                'receiver_name' => $parcel->receiver_name, 'receiver_phone' => $parcel->receiver_phone, 'receiver_address' => $parcel->receiver_address, 'city_id' => (string) $parcel->courier_city_id,
                'reference' => (string) $parcel->reference, 'contents' => (string) $parcel->contents, 'pieces' => (string) $parcel->pieces, 'weight_kg' => $plain($parcel->weight_grams / 1000),
                'length_cm' => $plain($parcel->length_cm), 'width_cm' => $plain($parcel->width_cm), 'height_cm' => $plain($parcel->height_cm),
                'cod_amount' => (float) $parcel->cod_amount > 0 ? $plain($parcel->cod_amount) : '', 'special_instructions' => (string) $parcel->special_instructions,
            ];
        }
    }

    public function updatedWalkIn(): void
    {
        $this->form = array_merge($this->form, ['customer_id' => '', 'sender_name' => '', 'sender_phone' => '', 'cod_amount' => '']);
        $this->askCode = false;
        $this->resetErrorBag();
    }

    public function updatedFormCustomerId(): void
    {
        $this->askCode = $this->form['customer_id'] !== ''
            && (bool) ShipperAccount::query()->where('customer_id', (int) $this->form['customer_id'])->value('otp_required');
    }

    protected function data(): array
    {
        return array_merge($this->form, ['customer_id' => $this->walkIn ? null : ($this->form['customer_id'] ?: null)], $this->parcelId ? [] : ['otp_required' => $this->askCode]);
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $user = Auth::user();

        if (! $this->walkIn && $this->form['customer_id'] === '') {
            $this->addError('form.customer_id', 'Choose the shipper, or tick walk-in.');

            return;
        }

        try {
            $parcel = $this->parcelId
                ? Consignments::update(Consignment::findOrFail($this->parcelId), $this->data())
                : Consignments::book($user->shop, $this->data(), $user->id, $this->chosenPaymentMethod());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(match ($key) { 'paymentMethod' => $key, 'otp_required' => 'askCode', default => 'form.'.$key }, $messages[0]);
            }

            return;
        }

        if ($this->parcelId) {
            $this->toastSuccess('Parcel '.$parcel->tracking_number.' saved.');
            $this->redirectRoute('parcels.show', $parcel, navigate: true);

            return;
        }

        // Ready for the same shipper's next parcel.
        $this->lastBookedId = $parcel->id;
        $this->form = array_merge(self::EMPTY, ['customer_id' => $this->walkIn ? '' : $this->form['customer_id']]);
        $this->updatedFormCustomerId();
        $this->toastSuccess('Booked: '.$parcel->tracking_number.'.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $quote = null;
        $walkInTotal = null;

        // Shown once there is enough to price it; everything else waits for Save.
        if ($this->form['city_id'] !== '' && is_numeric($this->form['weight_kg']) && ($this->walkIn || $this->form['customer_id'] !== '')) {
            try {
                $quote = Consignments::check($shop, array_merge($this->data(), ['sender_name' => 'x', 'receiver_name' => 'x', 'receiver_address' => 'x', 'receiver_phone' => '03001234567']), $this->parcelId ? Consignment::find($this->parcelId) : null);
                $walkInTotal = $this->walkIn ? Consignments::walkInTotal($shop, $quote, ...$this->chosenPaymentMethod()) : null;
            } catch (ValidationException) {
                $quote = null;
            }
        }

        $cities = CourierCity::query()->where(fn ($q) => $q->where('is_active', true)->when($this->parcelId, fn ($q) => $q->orWhere('id', (int) $this->form['city_id'])))
            ->orderBy('name')->get(['id', 'name']);
        $cityName = $cities->firstWhere('id', (int) $this->form['city_id'])?->name;

        return [
            'shippers' => Customer::query()->orderBy('name')->get(['id', 'name', 'business_name', 'phone']),
            'cities' => $cities,
            'risk' => ReceiverRisk::check($shop->id, $this->form['receiver_phone'], $this->form['receiver_address'], $cityName, $this->parcelId),
            'canSendCodes' => ! $this->parcelId && ShipperAccounts::canSendCodes($shop->id),
            'quote' => $quote,
            'walkInTotal' => $walkInTotal,
            'accounts' => $this->paymentAccounts(),
            'noCard' => RateCard::query()->doesntExist(),
            'canSetUp' => Auth::user()->hasAccessTo('parcel-setup'),
            'lastBooked' => $this->lastBookedId ? Consignment::find($this->lastBookedId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('parcels.index') }}" back-label="Parcels" subtitle="The charge is worked out from the shipper's rate card">{{ $parcelId ? 'Edit Parcel' : 'Book Parcel' }}</x-ui.page-header>
    </x-slot>

    @if ($noCard)
        <x-ui.note data-no-rate-card>You need a rate card before you can book. @if ($canSetUp)<a href="{{ route('courier-setup.index') }}" wire:navigate class="font-semibold text-link">Make one on Courier Setup</a>.@else Ask the owner to make one on Courier Setup.@endif</x-ui.note>
    @endif

    @if ($lastBooked)
        <x-ui.card class="mb-4" data-last-booked>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-ink">Booked <a href="{{ route('parcels.show', $lastBooked) }}" wire:navigate class="font-bold text-link">{{ $lastBooked->tracking_number }}</a> to {{ $lastBooked->receiver_name }}, {{ $lastBooked->city_name }}.</p>
                <div class="flex gap-4 text-sm font-semibold">
                    @if ($lastBooked->sale_id)<a href="{{ route('sales.show', $lastBooked->sale_id) }}" wire:navigate class="text-link">Receipt</a>@endif
                    <a href="{{ route('parcels.label', $lastBooked) }}" class="text-link">Print Label</a>
                </div>
            </div>
        </x-ui.card>
    @endif

    <form wire:submit="save" class="grid gap-4 lg:grid-cols-3" data-parcel-form>
        <div class="space-y-4 lg:col-span-2">
            <x-ui.card title="From">
                @unless ($parcelId)
                    <x-ui.checkbox wire:model.live="walkIn" value="1" label="Walk-in: no account, pays now" class="mb-3" />
                @endunless
                @if ($walkIn)
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="Sender" name="form.sender_name" for="senderName"><x-ui.input wire:model="form.sender_name" id="senderName" /></x-ui.field>
                        <x-ui.field label="Sender's phone" name="form.sender_phone" for="senderPhone" help="Optional"><x-ui.input wire:model="form.sender_phone" id="senderPhone" type="tel" /></x-ui.field>
                    </div>
                @elseif ($parcelId)
                    <p class="text-sm font-semibold text-ink">{{ $form['sender_name'] }}</p>
                @else
                    <div wire:key="shipper-{{ $form['customer_id'] }}">
                        <x-ui.field label="Shipper" name="form.customer_id" for="shipperId">
                            <x-ui.select wire:model.live="form.customer_id" id="shipperId">
                                <option value="">Choose…</option>
                                @foreach ($shippers as $option)<option value="{{ $option->id }}">{{ $option->business_name ?: $option->name }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>@endforeach
                            </x-ui.select>
                        </x-ui.field>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card title="To">
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Receiver" name="form.receiver_name" for="receiverName"><x-ui.input wire:model="form.receiver_name" id="receiverName" /></x-ui.field>
                    <x-ui.field label="Phone" name="form.receiver_phone" for="receiverPhone"><x-ui.input wire:model.blur="form.receiver_phone" id="receiverPhone"
                        type="tel" placeholder="03xx xxxxxxx" /></x-ui.field>
                    <div wire:key="to-city-{{ $form['city_id'] }}">
                        <x-ui.field label="City or area" name="form.city_id" for="cityId">
                            <x-ui.select wire:model.live="form.city_id" id="cityId">
                                <option value="">Choose…</option>
                                @foreach ($cities as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
                            </x-ui.select>
                        </x-ui.field>
                    </div>
                    <x-ui.field label="Address" name="form.receiver_address" for="receiverAddress"><x-ui.input wire:model.blur="form.receiver_address" id="receiverAddress" /></x-ui.field>
                </div>
                <x-parcels.receiver-risk :risk="$risk" full class="mt-3 mb-0" />
                @if ($canSendCodes || $askCode)
                    <div class="mt-3">
                        <x-ui.checkbox wire:model="askCode" value="1" label="Ask the receiver for a code at the door (sent to their phone)" />
                        <x-ui.error :messages="$errors->get('askCode')" />
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card title="Parcel">
                <div class="grid gap-3 sm:grid-cols-3">
                    <x-ui.field label="Weight (kg)" name="form.weight_kg" for="weightKg"><x-ui.input wire:model.live.debounce.400ms="form.weight_kg" id="weightKg" type="number" min="0" step="0.001" /></x-ui.field>
                    <x-ui.field label="Pieces" name="form.pieces" for="pieces"><x-ui.input wire:model="form.pieces" id="pieces" type="number" min="1" max="999" /></x-ui.field>
                    @if (! $walkIn)
                        <x-ui.field label="COD to collect (Rs)" name="form.cod_amount" for="codAmount" help="Blank: already paid"><x-ui.input wire:model.live.debounce.400ms="form.cod_amount" id="codAmount" type="number" min="0" step="0.01" /></x-ui.field>
                    @endif
                    <x-ui.field label="Length (cm)" name="form.length_cm" for="lengthCm" help="For a big, light box"><x-ui.input wire:model.live.debounce.400ms="form.length_cm" id="lengthCm" type="number" min="0" step="0.1" /></x-ui.field>
                    <x-ui.field label="Width (cm)" name="form.width_cm" for="widthCm"><x-ui.input wire:model.live.debounce.400ms="form.width_cm" id="widthCm" type="number" min="0" step="0.1" /></x-ui.field>
                    <x-ui.field label="Height (cm)" name="form.height_cm" for="heightCm"><x-ui.input wire:model.live.debounce.400ms="form.height_cm" id="heightCm" type="number" min="0" step="0.1" /></x-ui.field>
                    <x-ui.field label="Order no." name="form.reference" for="reference" help="Optional: the shipper's own"><x-ui.input wire:model="form.reference" id="reference" /></x-ui.field>
                    <x-ui.field label="Contents" name="form.contents" for="contents" help="Optional"><x-ui.input wire:model="form.contents" id="contents" /></x-ui.field>
                    <x-ui.field label="Note for the rider" name="form.special_instructions" for="instructions" help="Optional"><x-ui.input wire:model="form.special_instructions" id="instructions" /></x-ui.field>
                </div>
            </x-ui.card>
        </div>

        <div>
            <x-ui.card title="Charge" class="lg:sticky lg:top-4">
                @if ($quote)
                    <dl class="space-y-1.5 text-sm" data-quote>
                        <div class="flex justify-between"><dt class="text-ink-muted">Weight charged</dt><dd class="tabular-nums text-ink">{{ \App\Models\Consignment::kilos($quote['charged_grams']) }}{{ $quote['charged_grams'] > $quote['weight_grams'] ? ' (by size)' : '' }}</dd></div>
                        <div class="flex justify-between"><dt class="text-ink-muted">Delivery</dt><dd class="tabular-nums text-ink">Rs {{ number_format($quote['delivery_charge'], 2) }}</dd></div>
                        @if ($quote['fuel_charge'] > 0)<div class="flex justify-between"><dt class="text-ink-muted">Fuel</dt><dd class="tabular-nums text-ink">Rs {{ number_format($quote['fuel_charge'], 2) }}</dd></div>@endif
                        @if ($quote['cod_fee'] > 0)<div class="flex justify-between"><dt class="text-ink-muted">COD fee</dt><dd class="tabular-nums text-ink">Rs {{ number_format($quote['cod_fee'], 2) }}</dd></div>@endif
                        @if (($walkInTotal['tax'] ?? 0) > 0)<div class="flex justify-between"><dt class="text-ink-muted">Sales tax</dt><dd class="tabular-nums text-ink">Rs {{ number_format($walkInTotal['tax'], 2) }}</dd></div>@endif
                        <div class="flex justify-between border-t border-line pt-1.5 text-base font-bold"><dt class="text-ink">Total</dt><dd class="tabular-nums text-ink" data-quote-total>Rs {{ number_format($walkInTotal['total'] ?? $quote['delivery_charge'] + $quote['fuel_charge'] + $quote['cod_fee'], 2) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-ink-faint">{{ $walkIn ? 'Paid now by the sender.' : 'Charged when it is delivered. If it comes back: Rs '.number_format($quote['return_charge'], 2).'.' }}</p>
                @else
                    <p class="text-sm text-ink-faint">Choose the {{ $walkIn ? 'city' : 'shipper and city' }} and enter the weight.</p>
                @endif

                @if ($walkIn && ! $parcelId)
                    <div class="mt-4" wire:key="walkin-pay-{{ $paymentMethod }}">
                        <x-ui.field label="Paid by" name="paymentMethod" for="walkInPaidBy">
                            <x-ui.select wire:model.live="paymentMethod" id="walkInPaidBy">
                                <option value="cash">Cash</option>
                                @foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->provider_type }}</option>@endforeach
                            </x-ui.select>
                        </x-ui.field>
                    </div>
                @endif

                <x-ui.button type="submit" class="mt-4 w-full" data-save-parcel>{{ $parcelId ? 'Save' : ($walkIn ? 'Take Payment & Book' : 'Book') }}</x-ui.button>
            </x-ui.card>
        </div>
    </form>
</div>
