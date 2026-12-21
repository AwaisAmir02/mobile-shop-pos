<?php

use App\Actions\CourierAreas;
use App\Actions\CourierSettings;
use App\Actions\RateCards;
use App\Enums\CityDelivery;
use App\Enums\CourierTool;
use App\Enums\ParcelUpdate;
use App\Livewire\Concerns\Toasts;
use App\Models\CourierCity;
use App\Models\CourierSetting;
use App\Models\CourierZone;
use App\Models\RateCard;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Courier Setup (Courier group): zones and the cities in each with who delivers there, rate cards, and the courier's own settings. */
new #[Layout('layouts.app')] #[Title('Courier Setup')] class extends Component
{
    use Toasts;

    public ?int $zoneId = null;
    public string $zoneName = '';

    public ?int $cityId = null;
    public string $cityName = '';
    public string $cityZone = '';
    public string $cityDelivery = 'own';
    public bool $cityActive = true;
    public string $citySearch = '';
    public string $cityBranch = '';

    public ?int $cardId = null;
    /** @var array<string, mixed> */
    public array $card = [];
    /** @var array<int|string, array{half_kg: string, one_kg: string, extra_kg: string}> */
    public array $rates = [];

    public string $trackingPrefix = '';
    public string $volumetricDivisor = '5000';
    /** @var list<string> ParcelUpdate values */
    public array $updates = [];
    public bool $codTaxEnabled = false;
    public string $codTaxRate = '';
    /** Empty: head office. */
    public string $partnerCodBranch = '';

    public function mount(): void
    {
        $settings = CourierSetting::of(Auth::user()->shop_id);
        $this->trackingPrefix = (string) $settings->tracking_prefix;
        $this->volumetricDivisor = (string) $settings->volumetric_divisor;
        $this->updates = array_column($settings->parcelUpdates(), 'value');
        $this->codTaxEnabled = (bool) $settings->cod_tax_enabled;
        $this->partnerCodBranch = (string) $settings->partner_cod_branch_id;
        $this->codTaxRate = $settings->cod_tax_rate === null ? '' : (string) (0 + $settings->cod_tax_rate);
    }

    public function editCard(?int $id = null): void
    {
        $card = $id ? RateCard::with('rates')->findOrFail($id) : null;
        $plain = fn ($value) => $value === null ? '' : (string) (0 + $value);
        $this->cardId = $card?->id;
        $this->card = [
            'name' => (string) $card?->name, 'fuel_percent' => $card ? $plain($card->fuel_percent) : '', 'cod_fee_percent' => $card ? $plain($card->cod_fee_percent) : '',
            'cod_fee_minimum' => $card ? $plain($card->cod_fee_minimum) : '', 'return_percent' => $card ? $plain($card->return_percent) : '100', 'is_default' => (bool) $card?->is_default,
        ];
        $this->rates = CourierZone::query()->pluck('id')->mapWithKeys(function ($zoneId) use ($card, $plain) {
            $rate = $card?->rates->firstWhere('courier_zone_id', $zoneId);

            return [$zoneId => ['half_kg' => $plain($rate?->half_kg), 'one_kg' => $plain($rate?->one_kg), 'extra_kg' => $plain($rate?->extra_kg)]];
        })->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'card-form');
    }

    public function saveCard(): void
    {
        $this->resetErrorBag();

        try {
            RateCards::save(Auth::user()->shop_id, $this->card, $this->rates, $this->cardId ? RateCard::findOrFail($this->cardId) : null);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(str_starts_with($key, 'rates') ? 'rates' : 'card.'.$key, $messages[0]);
            }

            return;
        }

        $this->dispatch('close-modal', name: 'card-form');
        $this->toastSuccess('Rate card saved. It applies to parcels booked from now on.');
    }

    public function deleteCard(int $id): void
    {
        try {
            RateCards::delete(RateCard::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function saveSettings(): void
    {
        $this->resetErrorBag();

        try {
            CourierSettings::save(Auth::user()->shop, ['tracking_prefix' => $this->trackingPrefix, 'volumetric_divisor' => $this->volumetricDivisor]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError(\Illuminate\Support\Str::camel($key), $messages[0]);
            }

            return;
        }

        $this->toastSuccess('Settings saved.');
    }

    public function saveUpdates(): void
    {
        abort_unless(Auth::user()->shop->usesTool(CourierTool::Tracking), 404);
        $this->resetErrorBag();

        try {
            CourierSettings::saveUpdates(Auth::user()->shop, $this->updates);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess('Messages saved.');
    }

    public function saveCodTax(): void
    {
        abort_unless(Auth::user()->shop->usesTool(CourierTool::Cod), 404);
        $this->resetErrorBag();

        try {
            CourierSettings::saveCodTax(Auth::user()->shop, $this->codTaxEnabled, $this->codTaxRate);
        } catch (ValidationException $e) {
            $this->addError('codTaxRate', collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($this->codTaxEnabled ? 'Saved. It comes off payouts from now on.' : 'Saved. No tax is withheld.');
    }

    /** Which branch Leopards and PostEx pay (networks only): a head office decision. */
    public function savePartnerCodBranch(): void
    {
        abort_unless($this->choosesPartnerBranch(), 403);
        $this->resetErrorBag();

        try {
            CourierSettings::savePartnerCodBranch(Auth::user()->shop, (int) $this->partnerCodBranch ?: null);
        } catch (ValidationException $e) {
            $this->addError('partnerCodBranch', collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Saved. COD they pay from now on goes there.');
    }

    protected function choosesPartnerBranch(): bool
    {
        $shop = Auth::user()->shop;

        return CourierNetwork::usedBy($shop) && $shop->usesTool(CourierTool::Forwarding) && $shop->usesTool(CourierTool::Cod) && CourierNetwork::atHeadOffice($shop->id);
    }

    public function editZone(?int $id = null): void
    {
        $zone = $id ? CourierZone::findOrFail($id) : null;
        $this->zoneId = $zone?->id;
        $this->zoneName = (string) $zone?->name;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'zone-form');
    }

    public function saveZone(): void
    {
        $this->resetErrorBag();

        try {
            CourierAreas::saveZone(Auth::user()->shop_id, $this->zoneName, $this->zoneId ? CourierZone::findOrFail($this->zoneId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'zone-form');
        $this->toastSuccess('Zone saved.');
    }

    public function removeZone(int $id): void
    {
        try {
            CourierAreas::removeZone(CourierZone::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function editCity(?int $id = null, ?int $zoneId = null): void
    {
        $city = $id ? CourierCity::findOrFail($id) : null;
        $this->cityId = $city?->id;
        $this->cityName = (string) $city?->name;
        $this->cityZone = (string) ($city?->courier_zone_id ?? $zoneId ?? '');
        $this->cityDelivery = ($city?->delivery ?? CityDelivery::Own)->value;
        $this->cityActive = $city?->is_active ?? true;
        $this->cityBranch = (string) $city?->branch_id;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'city-form');
    }

    public function saveCity(): void
    {
        $this->resetErrorBag();
        $shopId = Auth::user()->shop_id;
        $branchId = CourierNetwork::usedBy($shopId) ? ((int) $this->cityBranch ?: null) : null;

        try {
            $added = $this->cityId
                ? (CourierAreas::saveCity($shopId, $this->cityName, (int) $this->cityZone ?: null, $this->cityDelivery, $this->cityActive, CourierCity::findOrFail($this->cityId), $branchId) ? 1 : 0)
                : CourierAreas::addMany($shopId, $this->cityName, (int) $this->cityZone ?: null, $this->cityDelivery, $branchId);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'city-form');
        $this->toastSuccess($this->cityId ? 'City saved.' : ($added === 1 ? '1 city added.' : $added.' cities added.'));
    }

    public function removeCity(int $id): void
    {
        CourierAreas::removeCity(CourierCity::findOrFail($id));
    }

    public function with(): array
    {
        return [
            'zones' => CourierZone::query()->with(['cities' => fn ($q) => $q->when($this->citySearch !== '', fn ($q) => $q->where('name', 'like', '%'.$this->citySearch.'%'))])->withCount('cities')->orderBy('sort_order')->get(),
            'branches' => CourierNetwork::usedBy(Auth::user()->shop) ? BranchContext::current()->branchesFor(Auth::user()->shop_id) : collect(),
            'deliveries' => CityDelivery::cases(),
            'cards' => RateCard::query()->withCount('rates')->orderByDesc('is_default')->orderBy('name')->get(),
            'examplePrefix' => CourierSettings::prefixFor(Auth::user()->shop),
            'paysCod' => Auth::user()->shop->usesTool(CourierTool::Cod),
            'sendsUpdates' => Auth::user()->shop->usesTool(CourierTool::Tracking),
            'choosesPartnerBranch' => $this->choosesPartnerBranch(),
            'noOwnCity' => CourierCity::query()->active()->where('delivery', CityDelivery::Own->value)->doesntExist(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Where you deliver, and what you charge">Courier Setup</x-ui.page-header>
    </x-slot>

    @if ($noOwnCity)
        <x-ui.note class="mb-4" data-no-own-city>Start with your own city: edit it below, move it to the zone it belongs in and set it to “Our own riders”. Add areas of your city too if you charge differently for them.</x-ui.note>
    @endif

    <x-ui.card>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-ink">Zones &amp; cities</h2>
                <p class="mt-1 text-xs text-ink-faint">Your rate cards charge by zone. A city says who delivers there: your own riders, or a courier you forward to.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="w-40"><x-ui.input wire:model.live.debounce.300ms="citySearch" aria-label="Find a city" placeholder="Find a city" /></div>
                <x-ui.button size="sm" variant="secondary" wire:click="editZone">Add Zone</x-ui.button>
                <x-ui.button size="sm" wire:click="editCity">Add Cities</x-ui.button>
            </div>
        </div>

        <div class="mt-4 grid gap-4 lg:grid-cols-3" data-zone-list>
            @foreach ($zones as $zone)
                <section wire:key="zone-{{ $zone->id }}" class="rounded-xl border border-line p-3">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold text-ink">{{ $zone->name }} <span class="font-normal text-ink-faint">({{ $zone->cities_count }})</span></h3>
                        <span class="shrink-0">
                            <x-ui.button size="sm" variant="ghost" wire:click="editZone({{ $zone->id }})">Rename</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="removeZone({{ $zone->id }})" confirm="Remove {{ $zone->name }}?">Remove</x-ui.button>
                        </span>
                    </div>
                    <ul class="mt-2 max-h-80 divide-y divide-line overflow-y-auto text-sm">
                        @forelse ($zone->cities as $city)
                            <li wire:key="city-{{ $city->id }}" class="flex items-center justify-between gap-2 py-1.5">
                                <span class="min-w-0"><span class="{{ $city->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $city->name }}</span>
                                    <span class="block text-xs text-ink-faint">{{ $branches->isNotEmpty() && $city->delivery === CityDelivery::Own ? ($branches->firstWhere('id', $city->branch_id)?->name ?? 'Head office').' delivers' : $city->delivery->label() }}</span></span>
                                <span class="shrink-0"><x-ui.button size="sm" variant="ghost" wire:click="editCity({{ $city->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="removeCity({{ $city->id }})" confirm="Remove {{ $city->name }}?">Remove</x-ui.button></span>
                            </li>
                        @empty
                            <li class="py-2 text-xs text-ink-faint">{{ $citySearch === '' ? 'No cities here yet.' : 'No match here.' }}</li>
                        @endforelse
                    </ul>
                </section>
            @endforeach
        </div>
    </x-ui.card>

    <div class="mt-4 grid gap-4 lg:grid-cols-3">
        <x-ui.card class="self-start lg:col-span-2">
            <div class="flex items-center justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-ink">Rate cards</h2>
                    <p class="mt-1 text-xs text-ink-faint">What you charge by zone and weight. Every shipper is on your default card unless you give them their own, on their page under Shippers.</p>
                </div>
                <x-ui.button size="sm" wire:click="editCard" class="shrink-0 whitespace-nowrap" data-add-card>Add Rate Card</x-ui.button>
            </div>
            <ul class="mt-3 divide-y divide-line text-sm" data-card-list>
                @forelse ($cards as $row)
                    <li wire:key="card-{{ $row->id }}" class="flex items-center justify-between gap-2 py-2">
                        <span><span class="font-semibold text-ink">{{ $row->name }}</span>@if ($row->is_default) <x-ui.badge variant="info">Default</x-ui.badge>@endif
                            <span class="block text-xs text-ink-faint">{{ $row->rates_count }} {{ $row->rates_count === 1 ? 'zone' : 'zones' }} priced{{ (float) $row->fuel_percent > 0 ? ' · fuel '.(0 + $row->fuel_percent).'%' : '' }} · returned parcels {{ 0 + $row->return_percent }}%</span></span>
                        <span class="shrink-0"><x-ui.button size="sm" variant="ghost" wire:click="editCard({{ $row->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="deleteCard({{ $row->id }})" confirm="Delete the {{ $row->name }} rate card?">Delete</x-ui.button></span>
                    </li>
                @empty
                    <li class="py-3 text-ink-muted">No rate card yet. You need one before you can book parcels.</li>
                @endforelse
            </ul>
        </x-ui.card>

        <div class="space-y-4">
        <x-ui.card>
            <form wire:submit="saveSettings" class="space-y-4" data-courier-settings>
                <h2 class="text-base font-bold text-ink">Settings</h2>
                <x-ui.field label="Tracking numbers start with" name="trackingPrefix" for="trackingPrefix" :help="'2 to 4 letters. Blank: '.$examplePrefix"><x-ui.input wire:model="trackingPrefix" id="trackingPrefix" maxlength="4" class="uppercase" /></x-ui.field>
                <x-ui.field label="Size to weight divisor" name="volumetricDivisor" for="volumetricDivisor" help="Length × width × height in cm ÷ this = kg charged, when a box is big but light. Most couriers use 5000."><x-ui.input wire:model="volumetricDivisor" id="volumetricDivisor" type="number" min="1000" max="10000" /></x-ui.field>
                <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.card>

        @if ($sendsUpdates)
            <x-ui.card>
                <form wire:submit="saveUpdates" class="space-y-4" data-parcel-updates>
                    <div>
                        <h2 class="text-base font-bold text-ink">WhatsApp messages</h2>
                        <p class="mt-1 text-xs text-ink-faint">Sent from your own number when a parcel moves. Meta may charge you for each one, so none is on until you choose it. Answering a tracking number needs nothing switched on here.</p>
                    </div>
                    @foreach (['Tell the receiver' => false, 'Tell the shipper' => true] as $heading => $toShipper)
                        <fieldset class="space-y-2"><legend class="mb-1 text-sm font-semibold text-ink">{{ $heading }}</legend>
                            @foreach (ParcelUpdate::cases() as $update)
                                @if ($update->toShipper() === $toShipper)<x-ui.checkbox wire:model="updates" value="{{ $update->value }}" :label="$update->label()" />@endif
                            @endforeach
                        </fieldset>
                    @endforeach
                    <x-ui.error :messages="$errors->get('updates')" />
                    <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif

        @if ($paysCod)
            <x-ui.card>
                <form wire:submit="saveCodTax" class="space-y-4" data-cod-tax-settings>
                    <div>
                        <h2 class="text-base font-bold text-ink">Tax on COD</h2>
                        <p class="mt-1 text-xs text-ink-faint">Withheld from what you pay shippers, on the full COD of each parcel, before your charges. This is your own rate: nothing here is checked with FBR or sent to it.</p>
                    </div>
                    <x-ui.checkbox wire:model="codTaxEnabled" value="1" label="Withhold tax from shippers' COD" />
                    <x-ui.field label="Rate %" name="codTaxRate" for="codTaxRate" help="Ask your tax adviser which rate applies"><x-ui.input wire:model="codTaxRate" id="codTaxRate" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                    <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif

        @if ($choosesPartnerBranch)
            <x-ui.card>
                <form wire:submit="savePartnerCodBranch" class="space-y-4" data-partner-branch>
                    <div>
                        <h2 class="text-base font-bold text-ink">COD from Leopards &amp; PostEx</h2>
                        <p class="mt-1 text-xs text-ink-faint">The branch they pay. It records the payment on COD Cash, and so can head office. If it is taken as cash there, send it to head office before shippers are paid from it.</p>
                    </div>
                    <x-ui.field label="Goes to" name="partnerCodBranch" for="partnerCodBranch">
                        <x-ui.select wire:model="partnerCodBranch" id="partnerCodBranch">
                            <option value="">Head office</option>
                            @foreach ($branches->where('is_main', false) as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
        </div>
    </div>

    <x-ui.modal name="card-form" max-width="2xl">
        <form wire:submit="saveCard" class="space-y-4 p-6" data-card-form>
            <h2 class="text-lg font-bold text-ink">{{ $cardId ? 'Edit rate card' : 'Add a rate card' }}</h2>
            <x-ui.field label="Name" name="card.name" for="cardName"><x-ui.input wire:model="card.name" id="cardName" placeholder="Standard" /></x-ui.field>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-xs text-ink-faint"><th class="py-1 pr-2 font-semibold">Zone</th><th class="py-1 pr-2 font-semibold">Up to 0.5 kg</th><th class="py-1 pr-2 font-semibold">Up to 1 kg</th><th class="py-1 font-semibold">Each extra kg</th></tr></thead>
                    <tbody>
                        @foreach ($zones as $zone)
                            <tr wire:key="rate-{{ $zone->id }}">
                                <td class="py-1 pr-2 text-ink">{{ $zone->name }}</td>
                                @foreach (['half_kg' => 'up to 0.5 kg', 'one_kg' => 'up to 1 kg', 'extra_kg' => 'each extra kg'] as $field => $what)
                                    <td class="py-1 pr-2"><x-ui.input wire:model="rates.{{ $zone->id }}.{{ $field }}" type="number" min="0" step="0.01" aria-label="{{ $zone->name }}, {{ $what }}" /></td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.error :messages="$errors->get('rates')" />
            <p class="text-xs text-ink-faint">Leave a zone blank if this card doesn't cover it. Leave 0.5 kg blank to charge the 1 kg price for it.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Fuel surcharge %" name="card.fuel_percent" for="cardFuel" help="Added to the delivery charge. Blank: none"><x-ui.input wire:model="card.fuel_percent" id="cardFuel" type="number" min="0" max="100" step="0.01" /></x-ui.field>
                <x-ui.field label="Returned parcel %" name="card.return_percent" for="cardReturn" help="Of the delivery charge and fuel, charged instead of them. 0: returns are free"><x-ui.input wire:model="card.return_percent" id="cardReturn" type="number" min="0" max="200" step="0.01" /></x-ui.field>
                <x-ui.field label="COD fee %" name="card.cod_fee_percent" for="cardCod" help="Of the cash collected. Blank: none"><x-ui.input wire:model="card.cod_fee_percent" id="cardCod" type="number" min="0" max="100" step="0.01" /></x-ui.field>
                <x-ui.field label="COD fee at least (Rs)" name="card.cod_fee_minimum" for="cardCodMin" help="Blank: no minimum"><x-ui.input wire:model="card.cod_fee_minimum" id="cardCodMin" type="number" min="0" step="0.01" /></x-ui.field>
            </div>
            <x-ui.checkbox wire:model="card.is_default" value="1" label="Default card: for every shipper without their own, and walk-ins" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'card-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="zone-form" max-width="sm">
        <form wire:submit="saveZone" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $zoneId ? 'Rename zone' : 'Add a zone' }}</h2>
            <x-ui.field label="Name" name="zoneName" for="zoneName"><x-ui.input wire:model="zoneName" id="zoneName" placeholder="Within city" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'zone-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="city-form" max-width="md">
        <form wire:submit="saveCity" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $cityId ? 'Edit city' : 'Add cities' }}</h2>
            @if ($cityId)
                <x-ui.field label="City or area" name="cityName" for="cityName"><x-ui.input wire:model="cityName" id="cityName" /></x-ui.field>
            @else
                <x-ui.field label="Cities or areas" name="cityName" for="cityName" help="One per line, or separated by commas."><textarea wire:model="cityName" id="cityName" rows="4" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            @endif
            <div wire:key="city-zone-{{ $cityId ?? 'new' }}-{{ $cityZone }}">
                <x-ui.field label="Zone" name="cityZone" for="cityZone">
                    <x-ui.select wire:model="cityZone" id="cityZone">
                        <option value="">Choose…</option>
                        @foreach ($zones as $zone)<option value="{{ $zone->id }}">{{ $zone->name }}</option>@endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <div wire:key="city-delivery-{{ $cityId ?? 'new' }}">
                <x-ui.field label="Who delivers there" name="cityDelivery" for="cityDelivery">
                    <x-ui.select wire:model="cityDelivery" id="cityDelivery">
                        @foreach ($deliveries as $delivery)<option value="{{ $delivery->value }}">{{ $delivery->label() }}</option>@endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            @if ($branches->isNotEmpty())
                <div wire:key="city-branch-{{ $cityId ?? 'new' }}">
                    <x-ui.field label="Which branch" name="cityBranch" for="cityBranch" help="Parcels for it travel to this branch, and its riders take them out">
                        <x-ui.select wire:model="cityBranch" id="cityBranch">
                            <option value="">Head office</option>
                            @foreach ($branches->where('is_main', false) as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                        </x-ui.select>
                    </x-ui.field>
                </div>
            @endif
            @if ($cityId)<x-ui.checkbox wire:model="cityActive" value="1" label="Taking parcels for it" />@endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'city-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
