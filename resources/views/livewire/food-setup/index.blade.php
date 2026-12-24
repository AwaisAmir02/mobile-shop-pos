<?php

use App\Actions\FoodSetup;
use App\Enums\FoodOrderType;
use App\Enums\Province;
use App\Livewire\Concerns\Toasts;
use App\Models\DiningTable;
use App\Models\Employee;
use App\Models\KitchenStation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Food Setup (Food group P1): the bill settings (dine-in, the shop's own
 * sales tax rates, service charge, tips), kitchen stations, tables, and the
 * staff who take orders and ride. Tax here is the shop's own rates and a
 * label for the bill: it does not connect to or file with any tax authority,
 * and the screen says so.
 */
new #[Layout('layouts.app')] #[Title('Food Setup')] class extends Component
{
    use Toasts;

    public bool $dineIn = true;
    public bool $taxEnabled = false;
    public string $taxAuthority = '';
    public string $province = '';
    public string $taxCashRate = '';
    public string $taxCardRate = '';
    public bool $taxInclusive = false;
    public string $serviceChargePercent = '';
    /** @var list<string> */
    public array $serviceChargeTypes = [];
    public bool $tipsEnabled = true;
    // P2
    public string $forfeitDays = '7';
    public bool $reservationDeposits = false;
    public string $reservationMinutes = '90';
    public string $holdMinutes = '15';
    public bool $qrNeedsApproval = true;

    public ?int $stationId = null;
    public string $stationName = '';

    public ?int $tableId = null;
    public string $tableName = '';
    public string $tableArea = '';
    public string $tableSeats = '';

    public string $staffName = '';
    public string $staffPhone = '';
    public string $staffRole = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->dineIn = (bool) $shop->food_dine_in;
        $this->taxEnabled = (bool) $shop->sales_tax_enabled;
        $this->taxAuthority = (string) $shop->sales_tax_authority;
        $this->province = (string) $shop->province?->value;
        $this->taxCashRate = (float) $shop->sales_tax_rate > 0 ? (string) (0 + $shop->sales_tax_rate) : '';
        $this->taxCardRate = (float) $shop->sales_tax_card_rate > 0 ? (string) (0 + $shop->sales_tax_card_rate) : '';
        $this->taxInclusive = (bool) $shop->sales_tax_inclusive;
        $this->serviceChargePercent = (float) $shop->food_service_charge_percent > 0 ? (string) (0 + $shop->food_service_charge_percent) : '';
        $this->serviceChargeTypes = $shop->food_service_charge_types ?? [FoodOrderType::DineIn->value];
        $this->tipsEnabled = (bool) $shop->food_tips_enabled;
        $this->forfeitDays = (string) $shop->catering_forfeit_days;
        $this->reservationDeposits = (bool) $shop->reservation_deposits;
        $this->reservationMinutes = (string) $shop->reservation_minutes;
        $this->holdMinutes = (string) $shop->reservation_hold_minutes;
        $this->qrNeedsApproval = (bool) $shop->qr_orders_need_approval;
    }

    public function saveSettings(): void
    {
        try {
            FoodSetup::saveSettings(Auth::user()->shop, [
                'food_dine_in' => $this->dineIn, 'sales_tax_enabled' => $this->taxEnabled, 'sales_tax_authority' => $this->taxAuthority,
                'province' => $this->province,
                'sales_tax_rate' => $this->taxCashRate, 'sales_tax_card_rate' => $this->taxCardRate, 'sales_tax_inclusive' => $this->taxInclusive,
                'food_service_charge_percent' => $this->serviceChargePercent, 'food_service_charge_types' => $this->serviceChargeTypes, 'food_tips_enabled' => $this->tipsEnabled,
                'catering_forfeit_days' => $this->forfeitDays, 'reservation_deposits' => $this->reservationDeposits, 'reservation_minutes' => $this->reservationMinutes,
                'reservation_hold_minutes' => $this->holdMinutes, 'qr_orders_need_approval' => $this->qrNeedsApproval,
            ]);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess('Bill settings saved. They apply to bills made from now on.');
    }

    public function editStation(?int $id = null): void
    {
        $station = $id ? KitchenStation::findOrFail($id) : null;
        $this->stationId = $station?->id;
        $this->stationName = (string) $station?->name;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'station-form');
    }

    public function saveStation(): void
    {
        try {
            FoodSetup::saveStation(Auth::user()->shop_id, $this->stationName, $this->stationId ? KitchenStation::findOrFail($this->stationId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'station-form');
        $this->toastSuccess('Station saved.');
    }

    public function removeStation(int $id): void
    {
        try {
            FoodSetup::removeStation(KitchenStation::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function editTable(?int $id = null): void
    {
        $table = $id ? DiningTable::findOrFail($id) : null;
        $this->tableId = $table?->id;
        $this->tableName = (string) $table?->name;
        $this->tableArea = (string) $table?->area;
        $this->tableSeats = (string) ($table?->seats ?? '');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'table-form');
    }

    public function saveTable(): void
    {
        try {
            FoodSetup::saveTable(Auth::user()->shop_id, ['name' => $this->tableName, 'area' => $this->tableArea, 'seats' => $this->tableSeats], $this->tableId ? DiningTable::findOrFail($this->tableId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'table-form');
        $this->toastSuccess('Table saved.');
    }

    public function removeTable(int $id): void
    {
        try {
            FoodSetup::removeTable(DiningTable::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function replaceCode(int $id): void
    {
        \App\Actions\GuestOrders::replaceCode(DiningTable::findOrFail($id));
        $this->toastSuccess('New code made. Print the new poster: the old one no longer works.');
    }

    public function addStaff(): void
    {
        $this->validate(['staffName' => ['required', 'string', 'max:100'], 'staffPhone' => ['nullable', 'string', 'max:20'], 'staffRole' => ['nullable', 'string', 'max:60']], [], ['staffName' => 'name']);
        Employee::create(['shop_id' => Auth::user()->shop_id, 'name' => trim($this->staffName), 'phone' => $this->staffPhone ?: null, 'designation' => $this->staffRole ?: null, 'rate' => 0, 'joined_on' => \App\Support\BatchExpiry::today()]);
        $this->reset('staffName', 'staffPhone', 'staffRole');
        $this->toastSuccess('Added. Set their pay on Payroll if you use it.');
    }

    public function with(): array
    {
        return [
            'shop' => Auth::user()->shop,
            'stations' => KitchenStation::query()->orderBy('sort_order')->orderBy('name')->get(),
            'tables' => DiningTable::query()->orderBy('area')->orderBy('sort_order')->orderBy('name')->get(),
            'staff' => Employee::query()->where('is_active', true)->orderBy('name')->get(),
            'types' => FoodOrderType::chargeableBy(Auth::user()->shop),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Your bill settings, kitchen stations, tables and staff">Food Setup</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card>
            <form wire:submit="saveSettings" class="space-y-4" data-bill-settings>
                <h2 class="text-base font-bold text-ink">Bill settings</h2>
                @if ($shop->usesTool(\App\Enums\FoodTool::Tables))
                    <x-ui.checkbox wire:model="dineIn" value="1" label="We seat customers (dine-in with tables). Off: counter, takeaway and delivery only." />
                    <x-ui.error :messages="$errors->get('dineIn')" />
                @endif

                <div class="space-y-2 rounded-xl border border-line p-3">
                    <x-ui.checkbox wire:model.live="taxEnabled" value="1" label="Add sales tax to bills" />
                    <p class="text-xs text-ink-faint">Your own rates, worked out on each bill: check them and your returns with your tax adviser. Nothing is sent to PRA, SRB, KPRA or FBR unless you connect one in Settings &rsaquo; Integrations &rsaquo; Tax authorities.</p>
                    @if ($taxEnabled)
                        <div class="grid gap-3 sm:grid-cols-3">
                            <x-ui.field label="Cash rate %" name="taxCashRate" for="taxCashRate"><x-ui.input wire:model="taxCashRate" id="taxCashRate" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                            <x-ui.field label="Card / wallet rate %" name="taxCardRate" for="taxCardRate"><x-ui.input wire:model="taxCardRate" id="taxCardRate" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                            <x-ui.field label="Label on the bill" name="taxAuthority" for="taxAuthority" help="Optional, e.g. your tax office"><x-ui.input wire:model="taxAuthority" id="taxAuthority" /></x-ui.field>
                            <x-ui.field label="Province" name="province" for="foodProvince" help="Where the business is registered">
                                <div wire:key="sel-province-{{ $province }}">
                                    <x-ui.select wire:model="province" id="foodProvince">
                                        <option value="">Not set</option>
                                        @foreach (Province::cases() as $p)
                                            <option value="{{ $p->value }}">{{ $p->label() }}</option>
                                        @endforeach
                                    </x-ui.select>
                                </div>
                            </x-ui.field>
                        </div>
                        <x-ui.checkbox wire:model="taxInclusive" value="1" label="My menu prices already include the tax" />
                    @endif
                </div>

                <div class="space-y-2 rounded-xl border border-line p-3">
                    <x-ui.field label="Service charge %" name="serviceChargePercent" for="serviceChargePercent" help="Blank or 0: no service charge."><x-ui.input wire:model="serviceChargePercent" id="serviceChargePercent" type="number" min="0" max="50" step="0.01" /></x-ui.field>
                    <div class="flex flex-wrap gap-3">
                        @foreach ($types as $type)
                            <x-ui.checkbox wire:model="serviceChargeTypes" value="{{ $type->value }}" :label="$type->label()" />
                        @endforeach
                    </div>
                    <x-ui.error :messages="$errors->get('serviceChargeTypes')" />
                </div>

                <x-ui.checkbox wire:model="tipsEnabled" value="1" label="Take tips on bills (paid to whoever took the order, on their payslip)" />

                @if ($shop->usesTool(\App\Enums\FoodTool::Catering))
                    <x-ui.field label="Catering deposit kept if cancelled within (days of the event)" name="forfeitDays" for="forfeitDays"><x-ui.input wire:model="forfeitDays" id="forfeitDays" type="number" min="0" max="90" /></x-ui.field>
                @endif
                @if ($shop->usesTool(\App\Enums\FoodTool::Reservations))
                    <div class="grid gap-3 sm:grid-cols-2" data-reservation-settings>
                        <x-ui.field label="A booking holds the table (minutes)" name="reservationMinutes" for="reservationMinutes"><x-ui.input wire:model="reservationMinutes" id="reservationMinutes" type="number" min="15" max="600" /></x-ui.field>
                        <x-ui.field label="Late after (minutes)" name="holdMinutes" for="holdMinutes"><x-ui.input wire:model="holdMinutes" id="holdMinutes" type="number" min="0" max="120" /></x-ui.field>
                    </div>
                    <x-ui.checkbox wire:model="reservationDeposits" value="1" label="Take a deposit on bookings (kept on a no-show)" />
                @endif
                @if ($shop->usesTool(\App\Enums\FoodTool::QrOrdering))
                    <x-ui.checkbox wire:model="qrNeedsApproval" value="1" label="Orders from the table QR wait for staff to approve them" />
                @endif
                <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.card>

        <div class="space-y-4">
            <x-ui.card>
                <div class="flex items-center justify-between"><h2 class="text-base font-bold text-ink">Kitchen stations</h2>
                    <span class="flex gap-2"><a href="{{ route('printers.index') }}" wire:navigate class="text-sm font-semibold text-link" data-printers-link>Printers</a><x-ui.button size="sm" variant="secondary" wire:click="editStation">Add Station</x-ui.button></span></div>
                <p class="mt-1 text-xs text-ink-faint">Each ticket prints per station: Grill, Tandoor, Drinks.</p>
                <ul class="mt-2 divide-y divide-line text-sm" data-station-list>
                    @foreach ($stations as $station)
                        <li wire:key="station-{{ $station->id }}" class="flex items-center justify-between py-2"><span class="text-ink">{{ $station->name }}</span>
                            <span><x-ui.button size="sm" variant="ghost" wire:click="editStation({{ $station->id }})">Rename</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="removeStation({{ $station->id }})" confirm="Remove {{ $station->name }}?">Remove</x-ui.button></span></li>
                    @endforeach
                </ul>
            </x-ui.card>

            @if ($shop->servesDineIn())
                <x-ui.card>
                    <div class="flex items-center justify-between"><h2 class="text-base font-bold text-ink">Tables</h2>
                        <span class="flex items-center gap-3">
                            @if ($tables->where('is_active', true)->isNotEmpty())
                                <a href="{{ route('food-setup.floor') }}" wire:navigate class="text-xs font-semibold text-link" data-arrange-floor>Arrange floor</a>
                            @endif
                            <x-ui.button size="sm" variant="secondary" wire:click="editTable">Add Table</x-ui.button>
                        </span></div>
                    <ul class="mt-2 divide-y divide-line text-sm" data-table-list>
                        @foreach ($tables as $table)
                            <li wire:key="table-{{ $table->id }}" class="flex items-center justify-between py-2"><span class="{{ $table->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $table->name }}{{ $table->area ? ' · '.$table->area : '' }}{{ $table->seats ? ' · '.$table->seats.' seats' : '' }}</span>
                                <span>
                                    @if ($shop->usesTool(\App\Enums\FoodTool::QrOrdering) && $table->is_active)
                                        <a href="{{ route('food-setup.table-qr', $table) }}" class="text-xs font-semibold text-link" data-table-qr="{{ $table->id }}">QR poster</a>
                                        <x-ui.button size="sm" variant="ghost" wire:click="replaceCode({{ $table->id }})" confirm="Make a new code for {{ $table->name }}? Its printed poster stops working.">New code</x-ui.button>
                                    @endif
                                    <x-ui.button size="sm" variant="ghost" wire:click="editTable({{ $table->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="removeTable({{ $table->id }})" confirm="Remove {{ $table->name }}?">Remove</x-ui.button></span></li>
                        @endforeach
                    </ul>
                </x-ui.card>
            @endif

            <x-ui.card>
                <h2 class="text-base font-bold text-ink">Staff</h2>
                <p class="mt-1 text-xs text-ink-faint">Waiters, cooks and riders. Orders are taken by them, tips go to them, and riders take deliveries out.</p>
                <ul class="mt-2 divide-y divide-line text-sm" data-staff-list>
                    @foreach ($staff as $person)
                        <li wire:key="staff-{{ $person->id }}" class="py-1.5 text-ink">{{ $person->name }}<span class="text-ink-faint">{{ $person->designation ? ' · '.$person->designation : '' }}{{ $person->phone ? ' · '.$person->phone : '' }}</span></li>
                    @endforeach
                </ul>
                <form wire:submit="addStaff" class="mt-3 grid gap-2 sm:grid-cols-4">
                    <x-ui.input wire:model="staffName" aria-label="Name" placeholder="Name" class="sm:col-span-2" />
                    <x-ui.input wire:model="staffRole" aria-label="Role" placeholder="Waiter / Rider" />
                    <x-ui.button type="submit" variant="secondary">Add</x-ui.button>
                    <x-ui.error class="sm:col-span-4" :messages="$errors->get('staffName')" />
                </form>
            </x-ui.card>
        </div>
    </div>

    <x-ui.modal name="station-form" max-width="sm">
        <form wire:submit="saveStation" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $stationId ? 'Rename station' : 'Add a station' }}</h2>
            <x-ui.field label="Name" name="stationName" for="stationName"><x-ui.input wire:model="stationName" id="stationName" placeholder="Grill" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'station-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="table-form" max-width="sm">
        <form wire:submit="saveTable" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $tableId ? 'Edit table' : 'Add a table' }}</h2>
            <x-ui.field label="Name" name="tableName" for="tableName"><x-ui.input wire:model="tableName" id="tableName" placeholder="T1" /></x-ui.field>
            <x-ui.field label="Area" name="tableArea" for="tableArea" help="Optional: Hall, Family, Roof"><x-ui.input wire:model="tableArea" id="tableArea" /></x-ui.field>
            <x-ui.field label="Seats" name="tableSeats" for="tableSeats" help="Optional"><x-ui.input wire:model="tableSeats" id="tableSeats" type="number" min="1" max="99" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'table-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
