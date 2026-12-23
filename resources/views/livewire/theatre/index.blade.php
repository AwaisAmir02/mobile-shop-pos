<?php

use App\Actions\Patients;
use App\Actions\TheatreBookings;
use App\Enums\TheatreStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Doctor;
use App\Models\Employee;
use App\Models\OperationTheatre;
use App\Models\Patient;
use App\Models\ServiceItem;
use App\Models\TheatreBooking;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Operation theatre bookings for a day: theatre, surgeon and anaesthetist,
 * the procedure (a fixed-price package from the service menu, or typed),
 * refused when the theatre or either doctor is already booked. Done
 * operations are billed onto the admission, or the payer account for a
 * day case.
 */
new #[Layout('layouts.app')] #[Title('Theatre')] class extends Component
{
    use Toasts;

    #[Url(except: '')]
    public string $day = '';

    public string $patientSearch = '';
    public ?int $patientId = null;
    public string $theatreId = '';
    public string $surgeonId = '';
    public string $anaesthetistId = '';
    public string $packageId = '';
    public string $procedureName = '';
    public string $price = '';
    public string $startsAt = '';
    public string $duration = '60';

    public function mount(): void
    {
        $this->day = $this->day ?: now('Asia/Karachi')->toDateString();
    }

    public function openBook(): void
    {
        $this->reset(['patientSearch', 'patientId', 'surgeonId', 'anaesthetistId', 'packageId', 'procedureName', 'price']);
        $this->startsAt = $this->day.'T09:00';
        $this->duration = '60';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'theatre-book');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function book(): void
    {
        $this->validate(['patientId' => ['required'], 'theatreId' => ['required'], 'surgeonId' => ['required'], 'startsAt' => ['required', 'date']],
            ['patientId.required' => 'Choose the patient.', 'surgeonId.required' => 'Choose the surgeon.']);
        $patient = Patient::findOrFail($this->patientId);

        try {
            TheatreBookings::book($patient, [
                'theatre_id' => (int) $this->theatreId, 'surgeon_id' => (int) $this->surgeonId, 'anaesthetist_id' => $this->anaesthetistId ?: null,
                'service_item_id' => $this->packageId ?: null, 'procedure_name' => $this->procedureName, 'price' => $this->price,
                'starts_at' => $this->startsAt, 'duration_minutes' => $this->duration,
            ], Admission::query()->where('patient_id', $patient->id)->open()->first(), Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'theatre-book');
        $this->toastSuccess('Booked.');
    }

    public function move(int $id, string $status): void
    {
        $this->act(fn () => TheatreBookings::move(TheatreBooking::findOrFail($id), TheatreStatus::from($status)), 'Updated.');
    }

    public function bill(int $id): void
    {
        $this->act(fn () => TheatreBookings::bill(TheatreBooking::findOrFail($id), Auth::user()), 'Billed.');
    }

    protected function act(callable $action, string $message): void
    {
        try {
            $action();
            $this->toastSuccess($message);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $theatres = OperationTheatre::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $this->theatreId = $this->theatreId ?: (string) ($theatres->first()?->id ?? '');
        $start = Carbon::parse($this->day, 'Asia/Karachi')->startOfDay()->utc();

        return [
            'theatres' => $theatres,
            'bookings' => TheatreBooking::query()->with('patient:id,name,mr_no', 'employee:id,name', 'theatre:id,name')
                ->whereBetween('starts_at', [$start, $start->copy()->addDay()])->orderBy('starts_at')->get(),
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'staff' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'packages' => ServiceItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']),
            'chosenPatient' => $this->patientId ? Patient::find($this->patientId) : null,
            'patientMatches' => mb_strlen($this->patientSearch) >= 2 ? Patients::search(Auth::user()->shop_id, $this->patientSearch)->orderBy('name')->limit(8)->get() : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Operation theatre bookings and packages">Theatre</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="Day" for="theatreDay"><x-ui.input type="date" wire:model.live="day" id="theatreDay" /></x-ui.field>
        <x-ui.button class="ml-auto" wire:click="openBook" :disabled="$theatres->isEmpty()" data-book-theatre>Book theatre</x-ui.button>
    </div>

    @if ($theatres->isEmpty())
        <x-ui.alert variant="info" class="mb-4">Add your operation theatres in Health Setup first.</x-ui.alert>
    @endif

    @if ($bookings->isEmpty())
        <x-ui.empty-state title="Nothing booked this day" />
    @else
        <x-ui.table :headers="['Time', 'Theatre', 'Patient', 'Procedure', 'Status', '']" data-theatre-bookings>
            @foreach ($bookings as $b)
                <tr wire:key="tb-{{ $b->id }}">
                    <td class="px-4 py-2.5 text-sm">{{ $b->starts_at->timezone('Asia/Karachi')->format('g:i A') }} <span class="block text-xs text-ink-faint">{{ $b->duration_minutes }} min</span></td>
                    <td class="px-4 py-2.5 text-sm">{{ $b->theatre?->name }}</td>
                    <td class="px-4 py-2.5 text-sm">{{ $b->patient?->name }} <span class="block text-xs text-ink-faint">{{ $b->patient?->mr_no }}</span></td>
                    <td class="px-4 py-2.5 text-sm">{{ $b->procedure_name }} <span class="block text-xs text-ink-faint">{{ $b->employee?->name }} · Rs {{ number_format((float) $b->price) }}</span></td>
                    <td class="px-4 py-2.5 text-sm"><x-ui.badge>{{ $b->status->label() }}</x-ui.badge></td>
                    <td class="px-4 py-2.5 text-right">
                        <div class="flex flex-wrap justify-end gap-1">
                            @if ($b->status === TheatreStatus::Booked)
                                <x-ui.button size="sm" variant="secondary" wire:click="move({{ $b->id }}, 'in_progress')">Start</x-ui.button>
                            @elseif ($b->status === TheatreStatus::InProgress)
                                <x-ui.button size="sm" variant="secondary" wire:click="move({{ $b->id }}, 'done')">Done</x-ui.button>
                            @endif
                            @if ($b->status === TheatreStatus::Done && $b->sale_id === null)
                                <x-ui.button size="sm" wire:click="bill({{ $b->id }})">Bill</x-ui.button>
                            @endif
                            @if (in_array($b->status, [TheatreStatus::Booked, TheatreStatus::InProgress], true))
                                <x-ui.button size="sm" variant="ghost" wire:click="move({{ $b->id }}, 'cancelled')" wire:confirm="Cancel this booking?">Cancel</x-ui.button>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="theatre-book" max-width="lg">
        <form wire:submit="book" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Book the theatre</h2>
            @if ($chosenPatient)
                <p class="text-sm">For <strong>{{ $chosenPatient->name }}</strong> · {{ $chosenPatient->mr_no }} <button type="button" class="text-link hover:underline" wire:click="$set('patientId', null)">change</button></p>
            @else
                <x-ui.field label="Patient" name="patientId" for="otPatient"><x-ui.input wire:model.live.debounce.300ms="patientSearch" id="otPatient" /></x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Theatre" name="theatreId" for="otTheatre">
                    <x-ui.select wire:model="theatreId" id="otTheatre">
                        @foreach ($theatres as $t)
                            <option value="{{ $t->id }}">{{ $t->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Surgeon" name="surgeonId" for="otSurgeon">
                    <x-ui.select wire:model="surgeonId" id="otSurgeon">
                        <option value="">Choose</option>
                        @foreach ($doctors as $d)
                            <option value="{{ $d->employee_id }}">{{ $d->displayName() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Anaesthetist" name="anaesthetistId" for="otAnaes">
                    <x-ui.select wire:model="anaesthetistId" id="otAnaes">
                        <option value="">—</option>
                        @foreach ($staff as $s)
                            <option value="{{ $s->id }}">{{ $s->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Package" name="packageId" for="otPackage">
                    <x-ui.select wire:model="packageId" id="otPackage">
                        <option value="">Type the procedure</option>
                        @foreach ($packages as $p)
                            <option value="{{ $p->id }}">{{ $p->name }} · Rs {{ number_format((float) $p->price) }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <x-ui.field label="Procedure" name="procedureName" for="otProcedure" help="Leave empty to use the package's name."><x-ui.input wire:model="procedureName" id="otProcedure" /></x-ui.field>
            <div class="grid grid-cols-3 gap-3">
                <x-ui.field label="Starts" name="startsAt" for="otStarts" class="col-span-2"><x-ui.input type="datetime-local" wire:model="startsAt" id="otStarts" /></x-ui.field>
                <x-ui.field label="Minutes" name="duration" for="otDuration"><x-ui.input type="number" min="15" step="15" wire:model="duration" id="otDuration" /></x-ui.field>
            </div>
            <x-ui.field label="Price" name="price" for="otPrice" help="Empty for the package price."><x-ui.input type="number" step="0.01" min="0" wire:model="price" id="otPrice" /></x-ui.field>
            <x-ui.error :messages="collect($errors->getMessages())->except(['patientId', 'theatreId', 'surgeonId'])->flatten()->all()" />
            <div class="flex justify-end"><x-ui.button type="submit">Book</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
