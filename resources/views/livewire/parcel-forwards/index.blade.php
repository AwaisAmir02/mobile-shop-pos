<?php

use App\Actions\ParcelForwards;
use App\Couriers\CourierException;
use App\Enums\CityDelivery;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierKey;
use App\Enums\Integration;
use App\Enums\ShipmentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\ConsignmentForward;
use App\Models\CourierCity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Partner Couriers (Courier group C4): parcels to hand on to Leopards or PostEx, and where the ones they have are. */
new #[Layout('layouts.app')] #[Title('Partner Couriers')] class extends Component
{
    use Toasts, WithPagination;

    #[Url]
    public string $tab = 'send';
    #[Url]
    public string $search = '';
    /** @var list<string> */
    public array $selected = [];

    public ?int $cityId = null;
    public string $partnerCourier = '';
    public string $partnerCity = '';

    public string $receivedBy = '';
    public ?int $parcelId = null;

    public function show(string $tab): void
    {
        $this->tab = $tab === 'with' ? 'with' : 'send';
        $this->selected = [];
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->selected = [];
        $this->resetPage();
    }

    /** A new courier's list is a different list. */
    public function updatedPartnerCourier(): void
    {
        $this->partnerCity = $this->guess();
    }

    public function chooseCity(int $cityId): void
    {
        $city = CourierCity::findOrFail($cityId);
        $this->cityId = $city->id;
        $this->partnerCourier = $city->partner_courier?->value ?? (string) ParcelForwards::connections($city->shop_id)->first()?->courier->value;
        $this->resetErrorBag();
        $this->partnerCity = $city->partner_city ?? $this->guess();
        $this->dispatch('open-modal', name: 'partner-city');
    }

    /** Their city with the same name as ours, if there is one. */
    protected function guess(): string
    {
        $name = mb_strtolower((string) CourierCity::find($this->cityId)?->name);

        return (string) collect($this->partnerCities())->search(fn (string $city) => mb_strtolower(trim($city)) === $name);
    }

    /** @return array<string, string> */
    protected function partnerCities(): array
    {
        $connection = ParcelForwards::connection(Auth::user()->shop_id, CourierKey::tryFrom($this->partnerCourier));

        try {
            return $connection === null ? [] : ParcelForwards::cities($connection);
        } catch (ValidationException $e) {
            $this->addError('partnerCourier', collect($e->errors())->flatten()->first());

            return [];
        }
    }

    public function saveCity(): void
    {
        $this->resetErrorBag();

        try {
            $city = ParcelForwards::setPartner(CourierCity::findOrFail($this->cityId), $this->partnerCourier, $this->partnerCity);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'partner-city');
        $this->toastSuccess($city->name.' goes with '.$city->partner_courier->label().' from now on.');
    }

    public function send(): void
    {
        $parcels = $this->waiting()->whereIn('id', array_map('intval', $this->selected))->orderBy('id')->limit(ParcelForwards::MAX)->get();

        if ($parcels->isEmpty()) {
            $this->toastError('Tick the parcels to send.');

            return;
        }

        $sent = 0;
        $problem = null;

        foreach ($parcels as $parcel) {
            try {
                ParcelForwards::send($parcel, Auth::id());
                $sent++;
            } catch (ValidationException $e) {
                $problem ??= $parcel->tracking_number.': '.collect($e->errors())->flatten()->first();
            }
        }

        $this->selected = array_values(array_diff($this->selected, $parcels->pluck('id')->map(fn ($id) => (string) $id)->all()));

        if ($problem !== null) {
            $this->toastError(($sent > 0 ? $sent.' sent. ' : '').'Not sent: '.$problem);
        } else {
            $this->toastSuccess(($sent === 1 ? '1 parcel' : $sent.' parcels').' booked. Print their labels under With Them.');
        }
    }

    public function check(int $forwardId): void
    {
        try {
            $forward = ParcelForwards::refresh(ConsignmentForward::findOrFail($forwardId));
            $this->toastSuccess($forward->tracking_number.': '.$forward->courier_status.'.');
        } catch (CourierException $e) {
            $this->toastError($e->getMessage());
        }
    }

    public function cancel(int $forwardId): void
    {
        $this->attempt(fn () => ParcelForwards::cancel(ConsignmentForward::findOrFail($forwardId), Auth::id()), 'Booking cancelled. The parcel is at your office.');
    }

    public function receiveBack(int $parcelId): void
    {
        $this->attempt(fn () => ParcelForwards::receiveBack(Consignment::findOrFail($parcelId), Auth::id()), 'At your office again.');
    }

    public function openDelivered(int $parcelId): void
    {
        $this->parcelId = Consignment::findOrFail($parcelId)->id;
        $this->reset('receivedBy');
        $this->dispatch('open-modal', name: 'partner-delivered');
    }

    public function delivered(): void
    {
        $this->attempt(fn () => ParcelForwards::delivered(Consignment::findOrFail($this->parcelId), $this->receivedBy, Auth::id()), 'Marked as delivered.');
        $this->dispatch('close-modal', name: 'partner-delivered');
    }

    protected function attempt(\Closure $action, string $done): void
    {
        try {
            $action();
            $this->toastSuccess($done);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    /** Parcels that could go now: those for partner cities, or any one looked up by its number. */
    protected function waiting(): Builder
    {
        $term = strtoupper(str_replace([' ', '-'], '', trim($this->search)));

        return Consignment::query()->with(['city'])->whereNull('run_sheet_id')->whereNull('courier_bag_id')->whereNull('courier_manifest_id')->whereNull('missing_since')
            ->whereIn('status', [ConsignmentStatus::Booked->value, ConsignmentStatus::PickedUp->value, ConsignmentStatus::AtOffice->value, ConsignmentStatus::Attempted->value])
            ->when($term !== '', fn ($q) => $q->where('tracking_number', 'like', '%'.$term.'%'), fn ($q) => $q
                ->whereNotIn('status', [ConsignmentStatus::Booked->value, ConsignmentStatus::PickedUp->value])->whereHas('city', fn ($q) => $q->where('delivery', CityDelivery::Partner->value)));
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $term = strtoupper(str_replace([' ', '-'], '', trim($this->search)));

        return [
            'connected' => Integration::Couriers->isConnected($shop),
            'history' => ConsignmentForward::query()->exists(),
            'couriers' => ParcelForwards::connections($shop->id)->pluck('courier'),
            'city' => $this->cityId ? CourierCity::find($this->cityId) : null,
            'partnerCities' => $this->cityId ? $this->partnerCities() : [],
        ] + ($this->tab === 'with'
            ? ['forwarded' => Consignment::query()->with('forward')->where('status', ConsignmentStatus::Forwarded->value)
                ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('tracking_number', 'like', '%'.$term.'%')->orWhereHas('forward', fn ($q) => $q->where('tracking_number', 'like', '%'.$term.'%'))))
                ->orderBy('id')->paginate(50)]
            : ['parcels' => $this->waiting()->orderBy('city_name')->orderBy('id')->paginate(50)]);
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Parcels for cities you don't reach, handed on to Leopards or PostEx">Partner Couriers</x-ui.page-header>
    </x-slot>

    <x-ui.connect-first
        :integration="Integration::Couriers"
        :connected="$connected"
        :history="$history"
        title="Deliver in cities your riders don't reach"
        description="Connect your own Leopards or PostEx account once. Then hand those parcels on from here, and your shippers still see one tracking number: yours."
        :points="['Book with them in one press, without typing it again', 'Their status brought here through the day', 'See the cash they still owe you, under COD Cash']"
        :tabs="['To Send', 'With Them']"
        :headers="['Parcel', 'City', 'COD', 'Goes with']"
        :rows="[
            ['CR482190337', 'Sukkur', 'Rs 3,200.00', ['badge' => 'PostEx', 'variant' => 'info']],
            ['CR771204518', 'Quetta', 'Rs 1,850.00', ['badge' => 'Leopards Courier', 'variant' => 'info']],
            ['CR650118294', 'Sukkur', 'Rs 5,400.00', ['badge' => 'PostEx', 'variant' => 'info']],
            ['CR318840762', 'Peshawar', 'None', ['badge' => 'Leopards Courier', 'variant' => 'info']],
        ]"
    >
        <div class="mb-4 flex flex-wrap items-center gap-2">
            <div class="flex flex-wrap gap-2" role="tablist" data-partner-tabs>
                @foreach (['send' => 'To Send', 'with' => 'With Them'] as $key => $label)
                    <button type="button" role="tab" wire:click="show('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" @class(['rounded-lg px-3 py-1.5 text-sm font-semibold', 'bg-primary text-on-primary' => $tab === $key, 'bg-surface-sunken text-ink-muted hover:text-ink' => $tab !== $key])>{{ $label }}</button>
                @endforeach
            </div>
            <span class="grow"></span>
            <div class="w-full sm:w-56"><x-ui.input wire:model.live.debounce.400ms="search" aria-label="Tracking number" placeholder="Tracking number" /></div>
        </div>

        @if ($tab === 'send')
            @if ($parcels->isEmpty())
                <x-ui.empty-state title="{{ $search === '' ? 'Nothing to hand on' : 'No parcel to send has that number' }}" description="Parcels at your office for a city set to “Forward to Leopards or PostEx” show here. Look up any other parcel by its number." />
            @else
                <x-ui.table :headers="['', 'Parcel', 'City', 'COD', 'Goes with']" data-to-send>
                    @foreach ($parcels as $parcel)
                        <tr wire:key="send-{{ $parcel->id }}">
                            <td class="px-4 py-3">@if ($parcel->city?->partner_courier)<input type="checkbox" wire:model.live="selected" value="{{ $parcel->id }}" aria-label="Send {{ $parcel->tracking_number }}" class="rounded border-line-strong text-link focus:ring-link">@endif</td>
                            <td class="px-4 py-3 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a><span class="block text-xs text-ink-faint">{{ $parcel->receiver_name }}, {{ $parcel->weightLabel() }}</span></td>
                            <td class="px-4 py-3 text-sm text-ink">{{ $parcel->city_name }}</td>
                            <td class="px-4 py-3 text-sm tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount, 2) : 'None' }}</td>
                            <td class="px-4 py-3 text-sm text-ink">
                                @if ($parcel->city?->partner_courier){{ $parcel->city->partner_courier->label() }}, {{ $parcel->city->partner_city_name }}@endif
                                @if ($parcel->city)<x-ui.button size="sm" variant="ghost" wire:click="chooseCity({{ $parcel->city->id }})">{{ $parcel->city->partner_courier ? 'Change' : 'Choose Courier' }}</x-ui.button>@endif
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <x-ui.button wire:click="send" wire:loading.attr="disabled" wire:target="send" :disabled="$selected === []">
                        <span wire:loading.remove wire:target="send">Send {{ count($selected) ?: '' }} with Partner</span><span wire:loading wire:target="send">Booking…</span>
                    </x-ui.button>
                    <p class="text-xs text-ink-faint">Up to {{ ParcelForwards::MAX }} at a time. They collect the COD and pay it to you.</p>
                </div>
                <div class="mt-4">{{ $parcels->links() }}</div>
            @endif
        @else
            @if ($forwarded->isEmpty())
                <x-ui.empty-state title="{{ $search === '' ? 'No parcels with a partner' : 'No parcel with a partner has that number' }}" description="Parcels you hand on stay here until they're delivered or back with you." />
            @else
                <x-ui.table :headers="['Parcel', 'With', 'City', 'Their status', '']" data-with-partner>
                    @foreach ($forwarded as $parcel)
                        @php($forward = $parcel->forward)
                        <tr wire:key="with-{{ $parcel->id }}">
                            <td class="px-4 py-3 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a><span class="block text-xs text-ink-faint">{{ (float) $parcel->cod_amount > 0 ? 'COD Rs '.number_format((float) $parcel->cod_amount, 2) : 'No COD' }}</span></td>
                            <td class="px-4 py-3 text-sm text-ink">{{ $parcel->forwarded_to?->label() }}<span class="block text-xs text-ink-faint">{{ $forward?->tracking_number }}</span></td>
                            <td class="px-4 py-3 text-sm text-ink">{{ $parcel->city_name }}</td>
                            <td class="px-4 py-3 text-sm"><x-ui.badge :variant="$forward?->status->variant() ?? 'neutral'">{{ $forward?->courier_status ?: $forward?->status->label() }}</x-ui.badge>
                                <span class="block text-xs {{ $forward?->last_error ? 'text-danger' : 'text-ink-faint' }}">{{ $forward?->last_error ?? ($forward?->last_checked_at ? 'Checked '.$forward->last_checked_at->diffForHumans() : 'Not checked yet') }}</span></td>
                            <td class="px-4 py-3 text-right text-sm">
                                @if ($forward)
                                    <a href="{{ route('parcel-forwards.label', $parcel) }}" target="_blank" class="px-2 font-semibold text-link">Label</a>
                                    <x-ui.button size="sm" variant="ghost" wire:click="check({{ $forward->id }})">Check</x-ui.button>
                                    @if ($forward->status === ShipmentStatus::Booked)<x-ui.button size="sm" variant="ghost" wire:click="cancel({{ $forward->id }})" confirm="Cancel this booking with {{ $forward->courier->label() }}?" confirm-label="Cancel Booking">Cancel</x-ui.button>@endif
                                @endif
                                <x-ui.button size="sm" variant="ghost" wire:click="openDelivered({{ $parcel->id }})">Delivered</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="receiveBack({{ $parcel->id }})" confirm="Is {{ $parcel->tracking_number }} back at your office?" confirm-label="Received Back">Received Back</x-ui.button>
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
                <div class="mt-4">{{ $forwarded->links() }}</div>
            @endif
        @endif
    </x-ui.connect-first>

    <x-ui.modal name="partner-city" max-width="md">
        <form wire:submit="saveCity" class="space-y-4 p-6" data-partner-city>
            <h2 class="text-lg font-bold text-ink">Who delivers in {{ $city?->name }}?</h2>
            <p class="text-sm text-ink-muted">Asked once. Every parcel for {{ $city?->name }} can then go with them.</p>
            <x-ui.field label="Courier" name="partnerCourier" for="partnerCourier">
                <select wire:model.live="partnerCourier" id="partnerCourier" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    @foreach ($couriers as $courier)<option value="{{ $courier->value }}">{{ $courier->label() }}</option>@endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="City on their list" name="partnerCity" for="partnerCity">
                <select wire:model="partnerCity" id="partnerCity" wire:key="partner-city-{{ $cityId }}-{{ $partnerCourier }}" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($partnerCities as $value => $name)<option value="{{ $value }}">{{ $name }}</option>@endforeach
                </select>
            </x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'partner-city' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="partner-delivered" max-width="md">
        <form wire:submit="delivered" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Delivered by them?</h2>
            <p class="text-sm text-ink-muted">This happens by itself when their system says so. Use it only if you know it was delivered and their status is stuck. The shipper is charged, and they owe you its COD.</p>
            <x-ui.field label="Who took it" name="receivedBy" for="partnerReceivedBy" help="Optional"><x-ui.input wire:model="receivedBy" id="partnerReceivedBy" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'partner-delivered' })">Back</x-ui.button><x-ui.button type="submit">Mark Delivered</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
