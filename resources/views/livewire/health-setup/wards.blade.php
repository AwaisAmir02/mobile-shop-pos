<?php

use App\Actions\HospitalSetup;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Department;
use App\Models\OperationTheatre;
use App\Models\Ward;
use App\Models\WardRoom;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** Health Setup › Wards & theatres: wards, their rooms with a daily rate and beds, and the operation theatres. */
new class extends Component
{
    use Toasts;

    public string $wardName = '';
    public string $wardDepartment = '';
    public bool $wardIcu = false;
    public ?int $roomWardId = null;
    public string $roomName = '';
    public string $roomRate = '';
    public string $roomBeds = '1';
    public string $theatreName = '';

    /** @var array<int, string> room id => rate being edited */
    public array $rates = [];

    public function addWard(): void
    {
        $this->attempt(fn () => HospitalSetup::saveWard(Auth::user()->shop_id, $this->wardName, $this->wardDepartment ? (int) $this->wardDepartment : null,
            isIcu: $this->wardIcu), 'Ward added.');
        $this->reset(['wardName', 'wardDepartment', 'wardIcu']);
    }

    public function toggleIcu(int $wardId): void
    {
        $ward = HospitalSetup::setIcu(Ward::findOrFail($wardId), ! Ward::findOrFail($wardId)->is_icu);
        $this->toastSuccess($ward->is_icu ? $ward->name.' is an ICU: its patients are charted hourly.' : $ward->name.' is a normal ward.');
    }

    public function openRoom(int $wardId): void
    {
        $this->roomWardId = Ward::findOrFail($wardId)->id;
        $this->reset(['roomName', 'roomRate']);
        $this->roomBeds = '1';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'room-form');
    }

    public function addRoom(): void
    {
        $this->validate(['roomRate' => ['required', 'numeric', 'min:0'], 'roomBeds' => ['required', 'integer', 'min:1', 'max:40']]);

        if ($this->attempt(fn () => HospitalSetup::addRoom(Ward::findOrFail($this->roomWardId), $this->roomName, (float) $this->roomRate, (int) $this->roomBeds), 'Room added.')) {
            $this->dispatch('close-modal', name: 'room-form');
        }
    }

    public function saveRate(int $roomId): void
    {
        $this->validate(["rates.$roomId" => ['required', 'numeric', 'min:0']]);
        HospitalSetup::setRate(WardRoom::findOrFail($roomId), (float) $this->rates[$roomId]);
        $this->toastSuccess('Rate saved. Patients already in the room keep their rate.');
    }

    public function addTheatre(): void
    {
        $this->attempt(fn () => HospitalSetup::saveTheatre(Auth::user()->shop_id, $this->theatreName), 'Theatre added.');
        $this->theatreName = '';
    }

    protected function attempt(callable $action, string $message): bool
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return false;
        }

        $this->toastSuccess($message);

        return true;
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $wards = Ward::query()->with(['rooms' => fn ($q) => $q->withCount('beds')->orderBy('name')])->orderBy('sort_order')->orderBy('name')->get();
        $this->rates += $wards->flatMap->rooms->mapWithKeys(fn ($r) => [$r->id => rtrim(rtrim((string) $r->daily_rate, '0'), '.')])->all();

        return [
            'wardsOn' => $shop->usesTool(HealthTool::Wards),
            'theatreOn' => $shop->usesTool(HealthTool::Theatre),
            'wards' => $wards,
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'theatres' => OperationTheatre::query()->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="space-y-6">
    @if ($wardsOn)
        <x-ui.card class="p-5">
            <h3 class="mb-3 font-semibold text-ink">Wards</h3>
            @foreach ($wards as $ward)
                <div class="mb-3 rounded-lg border border-line p-3" wire:key="w-{{ $ward->id }}">
                    <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <strong class="text-sm">{{ $ward->name }} @if ($ward->is_icu)<x-ui.badge variant="danger">ICU</x-ui.badge>@endif</strong>
                        <div class="flex gap-1">
                            <x-ui.button size="sm" variant="ghost" wire:click="toggleIcu({{ $ward->id }})" data-toggle-icu>{{ $ward->is_icu ? 'Not an ICU' : 'Make it an ICU' }}</x-ui.button>
                            <x-ui.button size="sm" variant="secondary" wire:click="openRoom({{ $ward->id }})">Add room</x-ui.button>
                        </div>
                    </div>
                    @foreach ($ward->rooms as $room)
                        <form wire:submit="saveRate({{ $room->id }})" class="flex flex-wrap items-center gap-2 py-1 text-sm" wire:key="r-{{ $room->id }}">
                            <span class="w-40">{{ $room->name }} · {{ $room->beds_count }} {{ str('bed')->plural($room->beds_count) }}</span>
                            <x-ui.input type="number" min="0" wire:model="rates.{{ $room->id }}" class="w-28" aria-label="Daily rate of {{ $room->name }}" />
                            <span class="text-ink-faint">a day</span>
                            <x-ui.button size="sm" variant="ghost" type="submit">Save</x-ui.button>
                        </form>
                    @endforeach
                </div>
            @endforeach
            <form wire:submit="addWard" class="flex flex-wrap gap-2">
                <x-ui.input wire:model="wardName" placeholder="General ward, Private rooms, ICU…" aria-label="Ward name" />
                @if ($departments->isNotEmpty())
                    <x-ui.select wire:model="wardDepartment" aria-label="Department">
                        <option value="">No department</option>
                        @foreach ($departments as $d)
                            <option value="{{ $d->id }}">{{ $d->name }}</option>
                        @endforeach
                    </x-ui.select>
                @endif
                <x-ui.checkbox wire:model="wardIcu" label="ICU / HDU" />
                <x-ui.button type="submit">Add ward</x-ui.button>
            </form>
            <x-ui.error :messages="$errors->get('wardName')" />
        </x-ui.card>
    @endif

    @if ($theatreOn)
        <x-ui.card class="p-5">
            <h3 class="mb-3 font-semibold text-ink">Operation theatres</h3>
            <p class="mb-2 text-sm">{{ $theatres->pluck('name')->join(', ') ?: 'None yet.' }}</p>
            <form wire:submit="addTheatre" class="flex gap-2">
                <x-ui.input wire:model="theatreName" placeholder="OT 1" aria-label="Theatre name" />
                <x-ui.button type="submit">Add</x-ui.button>
            </form>
            <x-ui.error :messages="$errors->get('theatreName')" />
            <p class="mt-3 text-xs text-ink-muted">Fixed-price procedure packages are services in the "Packages" category of your service menu.</p>
        </x-ui.card>
    @endif

    <x-ui.modal name="room-form" max-width="md">
        <form wire:submit="addRoom" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Add a room</h2>
            <x-ui.field label="Room" name="roomName" for="roomName"><x-ui.input wire:model="roomName" id="roomName" placeholder="Room 1, Bay A…" /></x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Daily rate" name="roomRate" for="roomRate"><x-ui.input type="number" min="0" wire:model="roomRate" id="roomRate" /></x-ui.field>
                <x-ui.field label="Beds" name="roomBeds" for="roomBeds"><x-ui.input type="number" min="1" max="40" wire:model="roomBeds" id="roomBeds" /></x-ui.field>
            </div>
            <div class="flex justify-end"><x-ui.button type="submit">Add</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
