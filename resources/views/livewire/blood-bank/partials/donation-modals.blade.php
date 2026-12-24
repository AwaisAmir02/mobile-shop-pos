{{-- The donations screen's modals (blood-bank.donations): take a donation, group it, screen it. --}}
<x-ui.modal name="bb-collect" max-width="lg">
    <form wire:submit="collect" class="space-y-4 p-6" data-collect-form>
        <h2 class="text-lg font-bold text-ink">Take a donation</h2>
        @if ($donor)
            <p class="text-sm">From <strong>{{ $donor->name }}</strong> <span class="text-ink-faint">{{ $donor->donor_no }}{{ $donor->blood_group ? ' · '.$donor->blood_group->label() : '' }}</span>
                <button type="button" class="ml-2 text-link hover:underline" wire:click="$set('donorId', null)">Change</button></p>
            @if ($ineligible)
                <x-ui.alert variant="danger" data-ineligible>{{ $ineligible }}</x-ui.alert>
            @endif
        @else
            <x-ui.field label="Donor" name="donor" for="dnDonor">
                <x-ui.input wire:model.live.debounce.300ms="donorSearch" id="dnDonor" placeholder="Name, donor no. or phone" />
            </x-ui.field>
            @foreach ($donorMatches as $m)
                <button type="button" class="block w-full rounded-lg px-3 py-2 text-left text-sm hover:bg-surface-sunken" wire:click="chooseDonor({{ $m->id }})"
                    wire:key="dm-{{ $m->id }}">{{ $m->name }} <span class="text-ink-faint">{{ $m->donor_no }}</span></button>
            @endforeach
            <p class="text-xs text-ink-muted">New donor? <a href="{{ route('blood-bank.donors') }}" class="text-link hover:underline" wire:navigate>Register them</a> first.</p>
        @endif
        <x-ui.error :messages="$errors->get('donor')" />

        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Kind" name="form.kind" for="dnKind">
                <div wire:key="sel-form.kind-{{ $form['kind'] ?? '' }}">
                    <x-ui.select wire:model.live="form.kind" id="dnKind">
                        @foreach (App\Enums\DonationKind::cases() as $k)
                            <option value="{{ $k->value }}">{{ $k->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="Taken at" name="form.collected_at" for="dnAt"><x-ui.input type="datetime-local" wire:model="form.collected_at" id="dnAt" /></x-ui.field>
        </div>
        @if (($form['kind'] ?? '') === App\Enums\DonationKind::Replacement->value)
            @if ($forPatient)
                <p class="text-sm">For <strong>{{ $forPatient->name }}</strong> <span class="text-ink-faint">{{ $forPatient->mr_no }}</span></p>
            @else
                <x-ui.field label="For which patient" name="form.for_patient_id" for="dnFor">
                    <x-ui.input wire:model.live.debounce.300ms="patientSearch" id="dnFor" placeholder="Name or MR no." />
                </x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" class="block w-full rounded-lg px-3 py-2 text-left text-sm hover:bg-surface-sunken" wire:click="choosePatient({{ $m->id }})"
                        wire:key="pm-{{ $m->id }}">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
        @endif

        <p class="text-sm font-semibold text-ink">Checks before donating</p>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            <x-ui.field label="Weight (kg)" name="form.weight_kg" for="dnWt"><x-ui.input type="number" step="0.1" wire:model="form.weight_kg" id="dnWt" /></x-ui.field>
            <x-ui.field label="Hb (g/dL)" name="form.hb" for="dnHb"><x-ui.input type="number" step="0.1" wire:model="form.hb" id="dnHb" /></x-ui.field>
            <x-ui.field label="Pulse" name="form.pulse" for="dnPulse"><x-ui.input type="number" wire:model="form.pulse" id="dnPulse" /></x-ui.field>
            <x-ui.field label="BP sys" name="form.bp_systolic" for="dnSys"><x-ui.input type="number" wire:model="form.bp_systolic" id="dnSys" /></x-ui.field>
            <x-ui.field label="BP dia" name="form.bp_diastolic" for="dnDia"><x-ui.input type="number" wire:model="form.bp_diastolic" id="dnDia" /></x-ui.field>
            <x-ui.field label="Bag (ml)" name="form.volume_ml" for="dnVol">
                <div wire:key="sel-form.volume_ml-{{ $form['volume_ml'] ?? '' }}">
                    <x-ui.select wire:model="form.volume_ml" id="dnVol">
                        <option value="450">450</option>
                        <option value="350">350</option>
                    </x-ui.select>
                </div>
            </x-ui.field>
        </div>

        <x-ui.field label="Kept as" name="components" for="dnComp">
            <div class="flex flex-wrap gap-x-4 gap-y-2" id="dnComp">
                @foreach (App\Enums\BloodComponent::cases() as $c)
                    <x-ui.checkbox wire:model="components" value="{{ $c->value }}" :label="$c->label()" />
                @endforeach
            </div>
        </x-ui.field>
        <p class="text-xs text-ink-muted">Whole blood on its own, or the components separated from the bag.</p>
        <x-ui.field label="Donor reaction, if any" name="form.donor_reaction" for="dnReact" help="Kept encrypted.">
            <x-ui.input wire:model="form.donor_reaction" id="dnReact" />
        </x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit">Take the donation</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-group" max-width="md">
    <form wire:submit="saveGroup" class="space-y-4 p-6" data-group-form>
        <h2 class="text-lg font-bold text-ink">Group {{ $testing?->donation_no }}</h2>
        <x-ui.field label="ABO and Rh(D)" name="group" for="grGroup">
            <div wire:key="sel-group-{{ $group }}">
                <x-ui.select wire:model="group" id="grGroup">
                    <option value="">Choose</option>
                    @foreach (App\Enums\BloodGroup::cases() as $g)
                        <option value="{{ $g->value }}">{{ $g->label() }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-screen" max-width="md">
    <form wire:submit="saveScreen" class="space-y-4 p-6" data-screen-form>
        <h2 class="text-lg font-bold text-ink">Screen {{ $testing?->donation_no }}</h2>
        <p class="text-sm text-ink-muted">Any reactive result throws away every unit from this bag and defers the donor for good, to be told and referred.
            Results are kept encrypted.</p>
        @foreach (App\Enums\TtiMarker::cases() as $m)
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm" wire:key="tti-{{ $m->value }}">
                <span>{{ $m->label() }}</span>
                <span class="flex gap-4">
                    <label class="flex items-center gap-1"><input type="radio" wire:model="results.{{ $m->value }}" value="non_reactive" class="border-line-strong"> Non-reactive</label>
                    <label class="flex items-center gap-1"><input type="radio" wire:model="results.{{ $m->value }}" value="reactive" class="border-line-strong"> Reactive</label>
                </span>
            </div>
            <x-ui.error :messages="$errors->get('results.'.$m->value)" />
        @endforeach
        <x-ui.error :messages="$errors->get('screening')" />
        <div class="flex justify-end"><x-ui.button type="submit">Save the results</x-ui.button></div>
    </form>
</x-ui.modal>
