<?php

use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\ServiceItem;
use App\Support\BookingSettings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Booking Page setup: the switch, the page's link, opening hours, how times
 * are offered, and which services customers may book. A class (a service
 * with more than one place) is booked at its own start times per weekday.
 */
new #[Layout('layouts.app')] #[Title('Booking Page')] class extends Component
{
    use Toasts;

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public bool $enabled = false;
    /** @var array<int, array{closed: bool, open: string, close: string}> */
    public array $hours = [];
    public string $slotMinutes = '30';
    public string $noticeMinutes = '120';
    public string $daysAhead = '14';
    public string $holdMinutes = '60';

    public ?int $classId = null;
    /** @var array<int, string> "07:00, 18:30" per weekday */
    public array $classTimes = [];

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $settings = BookingSettings::for($shop);
        $this->enabled = (bool) $shop->online_booking_enabled;

        foreach (self::DAYS as $day => $name) {
            $row = $settings->hours[$day];
            $this->hours[$day] = ['closed' => $row === null, 'open' => $row['open'] ?? '10:00', 'close' => $row['close'] ?? '20:00'];
        }

        $this->slotMinutes = (string) $settings->slotMinutes;
        $this->noticeMinutes = (string) $settings->noticeMinutes;
        $this->daysAhead = (string) $settings->daysAhead;
        $this->holdMinutes = (string) $settings->holdMinutes;
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $this->validate([
            'noticeMinutes' => ['required', 'integer', 'min:0', 'max:2880'],
            'daysAhead' => ['required', 'integer', 'min:1', 'max:60'],
            'holdMinutes' => ['required', 'integer', 'min:15', 'max:1440'],
        ], [], ['noticeMinutes' => 'notice', 'daysAhead' => 'days ahead', 'holdMinutes' => 'hold time']);

        $shop = Auth::user()->shop;
        BookingSettings::save($shop, $this->hours, (int) $this->slotMinutes, (int) $this->noticeMinutes, (int) $this->daysAhead, (int) $this->holdMinutes);
        $shop->forceFill(['online_booking_enabled' => $this->enabled])->save();

        if ($this->enabled) {
            BookingSettings::token($shop);
        }

        $this->toastSuccess($this->enabled ? 'Saved. Your booking page is on.' : 'Saved. Your booking page is off.');
    }

    public function newLink(): void
    {
        BookingSettings::rotate(Auth::user()->shop);
        $this->toastSuccess('New link made. The old link no longer works.');
    }

    public function toggleService(int $id): void
    {
        $service = ServiceItem::findOrFail($id);
        $service->update(['bookable_online' => ! $service->bookable_online]);
    }

    public function openClassTimes(int $id): void
    {
        $service = ServiceItem::findOrFail($id);
        $this->resetErrorBag();
        $this->classId = $service->id;
        $this->classTimes = collect(self::DAYS)->map(fn ($name, $day) => implode(', ', $service->classTimesOn($day)))->all();
        $this->dispatch('open-modal', name: 'class-times');
    }

    public function saveClassTimes(): void
    {
        $this->resetErrorBag();
        $service = ServiceItem::findOrFail($this->classId);
        $times = [];

        foreach (self::DAYS as $day => $name) {
            $list = collect(preg_split('/[\s,]+/', (string) ($this->classTimes[$day] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
            $bad = $list->reject(fn ($t) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t));

            if ($bad->isNotEmpty()) {
                throw ValidationException::withMessages(["classTimes.{$day}" => 'Write times as 24-hour HH:MM, e.g. 07:00, 18:30.']);
            }

            $times[(string) $day] = $list->unique()->sort()->values()->all();
        }

        $service->update(['class_times' => $times]);
        $this->dispatch('close-modal', name: 'class-times');
        $this->toastSuccess('Class times saved.');
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;

        return [
            'pageUrl' => $shop->booking_token ? BookingSettings::pageUrl($shop) : null,
            'services' => ServiceItem::query()->where('is_active', true)->orderBy('name')->get(),
            'hasStaff' => Employee::query()->where('is_active', true)->where('takes_appointments', true)->exists(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Your public booking page: hours, times and what can be booked">Booking Page</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="online-booking" label="Online booking sections" />

    <div class="space-y-6">
        <x-ui.card title="Page" data-booking-setup>
            <form wire:submit="save" class="space-y-5">
                <x-ui.checkbox wire:model="enabled" label="Customers can book themselves on my booking page" data-booking-enabled />

                @if ($pageUrl)
                    <div class="flex flex-wrap items-center gap-2" data-booking-url>
                        <code class="break-all rounded-lg bg-surface-sunken px-3 py-1.5 text-sm text-ink">{{ $pageUrl }}</code>
                        <x-ui.button size="sm" variant="secondary" type="button" wire:click="newLink" wire:confirm="Make a new link? The old one stops working.">New link</x-ui.button>
                    </div>
                @endif

                <div>
                    <p class="text-sm font-medium text-ink">Opening hours</p>
                    <div class="mt-2 space-y-2">
                        @foreach ($this::DAYS as $day => $name)
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1" wire:key="hours-{{ $day }}">
                                <span class="w-24 text-sm text-ink">{{ $name }}</span>
                                <x-ui.checkbox wire:model.live="hours.{{ $day }}.closed" label="Closed" />
                                @unless ($hours[$day]['closed'])
                                    <div class="flex items-center gap-2" data-hours="{{ $day }}">
                                        <div class="w-36"><x-ui.input type="time" wire:model="hours.{{ $day }}.open" aria-label="{{ $name }} opens" /></div>
                                        <span class="text-sm text-ink-faint">to</span>
                                        <div class="w-36"><x-ui.input type="time" wire:model="hours.{{ $day }}.close" aria-label="{{ $name }} closes" /></div>
                                    </div>
                                @endunless
                            </div>
                            <x-ui.error :messages="$errors->get('hours.'.$day)" />
                        @endforeach
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <x-ui.field label="Times every" name="slotMinutes" for="slotMinutes">
                        <x-ui.select wire:model="slotMinutes" id="slotMinutes">
                            @foreach (BookingSettings::SLOTS as $minutes)
                                <option value="{{ $minutes }}">{{ $minutes }} minutes</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Notice needed (minutes)" name="noticeMinutes" for="noticeMinutes" help="How soon before a time it can still be booked">
                        <x-ui.input wire:model="noticeMinutes" id="noticeMinutes" type="number" min="0" max="2880" />
                    </x-ui.field>
                    <x-ui.field label="Days ahead" name="daysAhead" for="daysAhead" help="How far ahead customers can book">
                        <x-ui.input wire:model="daysAhead" id="daysAhead" type="number" min="1" max="60" />
                    </x-ui.field>
                    <x-ui.field label="Hold a freed place for (minutes)" name="holdMinutes" for="holdMinutes" help="For the person offered it from the waitlist">
                        <x-ui.input wire:model="holdMinutes" id="holdMinutes" type="number" min="15" max="1440" />
                    </x-ui.field>
                </div>

                <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.card>

        <x-ui.card title="What can be booked" :padding="false" data-bookable-services
            description="Tick the services customers may book. A service with one place is booked with any free staff member who takes appointments; a class at its own times.">
            @unless ($hasStaff)
                <p class="px-5 pt-4 text-sm text-warning" data-no-staff>No staff member is marked as taking appointments, so only classes can be booked. Mark them under Staff.</p>
            @endunless
            @if ($services->isEmpty())
                <p class="px-5 py-8 text-center text-sm text-ink-faint">No services yet. Add them on the service menu first.</p>
            @else
                <x-ui.table :headers="['Online', 'Service', 'Booked as', '']">
                    @foreach ($services as $service)
                        <tr wire:key="bookable-{{ $service->id }}" data-bookable="{{ $service->id }}">
                            <td class="px-4 py-2.5"><input type="checkbox" @checked($service->bookable_online) wire:click="toggleService({{ $service->id }})"
                                class="h-4 w-4 rounded border-line-strong text-primary" aria-label="Book {{ $service->name }} online"></td>
                            <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $service->name }}</td>
                            <td class="px-4 py-2.5 text-sm text-ink-muted">
                                @if ($service->isClass())
                                    @php($count = collect($this::DAYS)->keys()->sum(fn ($day) => count($service->classTimesOn($day))))
                                    Class · {{ $service->capacity }} places · {{ $count ? $count.' times a week' : 'no times set yet' }}
                                @else
                                    {{ $service->duration_minutes }} min with one staff member
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                @if ($service->isClass())
                                    <x-ui.button size="sm" variant="secondary" wire:click="openClassTimes({{ $service->id }})" data-class-times="{{ $service->id }}">Class times</x-ui.button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    </div>

    <x-ui.modal name="class-times" max-width="md">
        <form wire:submit="saveClassTimes" class="space-y-3 p-6">
            <h2 class="text-lg font-bold text-ink">Class times</h2>
            <p class="text-sm text-ink-muted">Start times for each day, 24-hour, separated by commas. Leave a day empty for no class.</p>
            @foreach ($this::DAYS as $day => $name)
                <x-ui.field :label="$name" :name="'classTimes.'.$day" :for="'classTimes'.$day">
                    <x-ui.input wire:model="classTimes.{{ $day }}" :id="'classTimes'.$day" placeholder="07:00, 18:30" />
                </x-ui.field>
            @endforeach
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'class-times' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
