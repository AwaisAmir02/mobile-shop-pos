{{-- The open visit's record (visits.show): the doctor writes, saves, then signs. --}}
@php($ta = 'block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link')
<x-ui.card class="p-5">
    <form wire:submit="save" class="space-y-4" data-record-form>
        <x-ui.field label="Complaint" name="form.complaint" for="complaint"><textarea wire:model="form.complaint" id="complaint" rows="2" class="{{ $ta }}"></textarea></x-ui.field>

        <div class="grid grid-cols-3 gap-3 sm:grid-cols-6">
            <x-ui.field label="BP sys" name="form.bp_systolic" for="bpSys"><x-ui.input type="number" wire:model="form.bp_systolic" id="bpSys" /></x-ui.field>
            <x-ui.field label="BP dia" name="form.bp_diastolic" for="bpDia"><x-ui.input type="number" wire:model="form.bp_diastolic" id="bpDia" /></x-ui.field>
            <x-ui.field label="Pulse" name="form.pulse" for="pulse"><x-ui.input type="number" wire:model="form.pulse" id="pulse" /></x-ui.field>
            <x-ui.field label="Temp °F" name="form.temperature" for="temp"><x-ui.input type="number" step="0.1" wire:model="form.temperature" id="temp" /></x-ui.field>
            <x-ui.field label="Weight kg" name="form.weight" for="weight"><x-ui.input type="number" step="0.1" wire:model="form.weight" id="weight" /></x-ui.field>
            <x-ui.field label="Sugar" name="form.sugar" for="sugar"><x-ui.input type="number" step="0.1" wire:model="form.sugar" id="sugar" /></x-ui.field>
        </div>

        <x-ui.field label="Examination" name="form.examination" for="exam"><textarea wire:model="form.examination" id="exam" rows="3" class="{{ $ta }}"></textarea></x-ui.field>
        <x-ui.field label="Diagnosis" name="form.diagnosis" for="diagnosis" help="Kept encrypted."><textarea wire:model="form.diagnosis" id="diagnosis" rows="2" class="{{ $ta }}"></textarea></x-ui.field>

        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field label="ICD-10 code" name="form.icd_code" for="icdCode" help="Any valid code; common ones are suggested."><x-ui.input wire:model="form.icd_code" id="icdCode" placeholder="J06.9" /></x-ui.field>
            <div class="sm:col-span-2">
                <x-ui.field label="Find a code" for="icdSearch"><x-ui.input wire:model.live.debounce.300ms="icdSearch" id="icdSearch" placeholder="fever, diabetes, J06…" /></x-ui.field>
                @foreach ($icdMatches as $code => $name)
                    <button type="button" wire:click="pickIcd('{{ $code }}')" class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-surface-sunken"><strong>{{ $code }}</strong> {{ $name }}</button>
                @endforeach
                @if (! empty($form['icd_code']) && ! empty($form['icd_label']))
                    <p class="mt-1 text-xs text-ink-muted">{{ $form['icd_code'] }} · {{ $form['icd_label'] }}</p>
                @endif
            </div>
        </div>

        <x-ui.field label="Advice" name="form.advice" for="advice"><textarea wire:model="form.advice" id="advice" rows="3" class="{{ $ta }}"></textarea></x-ui.field>
        <x-ui.field label="Follow-up on" name="form.follow_up_on" for="followUp" class="w-48"><x-ui.input type="date" wire:model="form.follow_up_on" id="followUp" /></x-ui.field>

        <div class="flex flex-wrap justify-end gap-2">
            <x-ui.button variant="secondary" type="submit">Save</x-ui.button>
            <x-ui.button type="button" wire:click="sign" wire:confirm="Sign this visit? After signing, changes are dated amendments." data-sign>Sign</x-ui.button>
        </div>
    </form>
</x-ui.card>
