{{-- The ER register's forms (emergency.index): logging an arrival, taking a patient, the complaint, and closing an arrival. --}}
<x-ui.modal name="er-log" max-width="lg">
    <form wire:submit="log" class="space-y-4 p-6" data-er-log-form>
        <h2 class="text-lg font-bold text-ink">Log an arrival</h2>
        @if ($chosen)
            <div class="flex items-center justify-between rounded-lg border border-line p-3 text-sm">
                <span><strong>{{ $chosen->name }}</strong> · {{ $chosen->mr_no }}</span>
                <x-ui.button size="sm" variant="ghost" wire:click="$set('patientId', null)">Change</x-ui.button>
            </div>
        @else
            <div>
                <x-ui.field label="Find the patient" for="erFind" help="Name, MR number, phone or CNIC. Not found? Fill in below to register them.">
                    <x-ui.input wire:model.live.debounce.300ms="patientSearch" id="erFind" autocomplete="off" />
                </x-ui.field>
                @foreach ($matches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})"
                        class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} · {{ $m->mr_no }}</button>
                @endforeach
            </div>
            <div class="grid gap-3 rounded-lg border border-line p-3 sm:grid-cols-2">
                <x-ui.field label="New patient's name" name="newPatient.name" for="erName" class="sm:col-span-2">
                    <x-ui.input wire:model="newPatient.name" id="erName" placeholder="Unknown male, about 30 (if not known)" />
                </x-ui.field>
                <x-ui.field label="Sex" name="newPatient.gender" for="erSex">
                    <div wire:key="sel-newPatient.gender-{{ $newPatient['gender'] ?? '' }}">
                        <x-ui.select wire:model="newPatient.gender" id="erSex">
                            <option value="">Not known</option>
                            @foreach (App\Enums\Gender::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->personLabel() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Age" name="newPatient.age" for="erAge"><x-ui.input type="number" min="0" max="120" wire:model="newPatient.age" id="erAge" /></x-ui.field>
                <x-ui.field label="Phone" name="newPatient.phone" for="erPhone" class="sm:col-span-2"><x-ui.input wire:model="newPatient.phone" id="erPhone" /></x-ui.field>
            </div>
        @endif
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="How they came" name="arrival.arrival_mode" for="erMode">
                <div wire:key="sel-arrival.arrival_mode-{{ $arrival['arrival_mode'] ?? '' }}">
                    <x-ui.select wire:model="arrival.arrival_mode" id="erMode">
                        @foreach (App\Enums\ArrivalMode::cases() as $mode)
                            <option value="{{ $mode->value }}">{{ $mode->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="Brought by" name="arrival.brought_by" for="erBy"><x-ui.input wire:model="arrival.brought_by" id="erBy" placeholder="Brother, Rescue 1122…" /></x-ui.field>
            <x-ui.field label="Arrived at" name="arrival.arrived_at" for="erAt"><x-ui.input type="datetime-local" wire:model="arrival.arrived_at" id="erAt" /></x-ui.field>
            @if ($clinical)
                <x-ui.field label="Triage" name="arrival.triage" for="erTriage">
                    <div wire:key="sel-arrival.triage-{{ $arrival['triage'] ?? '' }}">
                        <x-ui.select wire:model="arrival.triage" id="erTriage">
                            <option value="">Later</option>
                            @foreach (App\Enums\TriagePriority::cases() as $p)
                                <option value="{{ $p->value }}">{{ $p->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            @endif
        </div>
        @if ($clinical)
            <x-ui.field label="Complaint" name="arrival.complaint" for="erComplaint" help="Kept encrypted; clinical staff only.">
                <x-ui.input wire:model="arrival.complaint" id="erComplaint" />
            </x-ui.field>
        @endif
        <x-ui.error :messages="$errors->get('patient')" />
        <div class="flex justify-end"><x-ui.button type="submit">Log arrival</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="er-take" max-width="md">
    <form wire:submit="take" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">ER doctor for {{ $actionArrival?->patient?->name }}</h2>
        <div wire:key="sel-doctorId-{{ $doctorId ?? '' }}">
            <x-ui.select wire:model="doctorId" aria-label="Doctor">
                <option value="">Choose the doctor</option>
                @foreach ($doctors as $d)
                    <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                @endforeach
            </x-ui.select>
        </div>
        <x-ui.error :messages="array_merge($errors->get('doctorId'), $errors->get('doctor'))" />
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="er-complaint" max-width="md">
    <form wire:submit="saveComplaint" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Complaint · {{ $actionArrival?->patient?->name }}</h2>
        <textarea wire:model="complaint" rows="3" aria-label="Complaint"
            class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="er-close" max-width="md">
    <form wire:submit="close" class="space-y-4 p-6" data-er-close-form>
        <h2 class="text-lg font-bold text-ink">{{ $actionArrival?->patient?->name }} leaves the ER</h2>
        <div wire:key="sel-outcome-{{ $outcome ?? '' }}">
            <x-ui.select wire:model.live="outcome" aria-label="What happened">
                @foreach (App\Actions\EmergencyArrivals::CLOSING as $o)
                    <option value="{{ $o->value }}">{{ $o->label() }}</option>
                @endforeach
            </x-ui.select>
        </div>
        @if ($outcome === 'referred')
            <x-ui.field label="Referred to" name="referredTo" for="erRef"><x-ui.input wire:model="referredTo" id="erRef" placeholder="Mayo Hospital, burns unit" /></x-ui.field>
        @endif
        <p class="text-sm text-ink-muted">To admit them, use Admit: the register closes itself when they get a bed.</p>
        <div class="flex justify-end"><x-ui.button type="submit">Close</x-ui.button></div>
    </form>
</x-ui.modal>
