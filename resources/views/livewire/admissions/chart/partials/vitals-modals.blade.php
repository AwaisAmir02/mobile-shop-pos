{{-- The vitals form and striking one out (admissions.chart.vitals). The ICU readings show in an ICU ward, or when switched on. --}}
<x-ui.modal name="vitals-form" max-width="lg">
    <form wire:submit="save" class="space-y-4 p-6" data-vitals-form>
        <h2 class="text-lg font-bold text-ink">Vitals</h2>
        <x-ui.field label="Taken at" name="form.taken_at" for="vTaken" class="sm:w-60"><x-ui.input type="datetime-local" wire:model="form.taken_at" id="vTaken" /></x-ui.field>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <x-ui.field label="BP sys" name="form.bp_systolic" for="vSys"><x-ui.input type="number" wire:model="form.bp_systolic" id="vSys" /></x-ui.field>
            <x-ui.field label="BP dia" name="form.bp_diastolic" for="vDia"><x-ui.input type="number" wire:model="form.bp_diastolic" id="vDia" /></x-ui.field>
            <x-ui.field label="Pulse" name="form.pulse" for="vPulse"><x-ui.input type="number" wire:model="form.pulse" id="vPulse" /></x-ui.field>
            <x-ui.field label="Temp °F" name="form.temperature" for="vTemp"><x-ui.input type="number" step="0.1" wire:model="form.temperature" id="vTemp" /></x-ui.field>
            <x-ui.field label="Resp / min" name="form.resp_rate" for="vResp"><x-ui.input type="number" wire:model="form.resp_rate" id="vResp" /></x-ui.field>
            <x-ui.field label="SpO2 %" name="form.spo2" for="vSpo2"><x-ui.input type="number" wire:model="form.spo2" id="vSpo2" /></x-ui.field>
            <x-ui.field label="Sugar mg/dL" name="form.sugar" for="vSugar"><x-ui.input type="number" step="0.1" wire:model="form.sugar" id="vSugar" /></x-ui.field>
            <x-ui.field label="Pain 0-10" name="form.pain" for="vPain"><x-ui.input type="number" min="0" max="10" wire:model="form.pain" id="vPain" /></x-ui.field>
        </div>
        @if ($icuView)
            <div class="grid grid-cols-2 gap-3 border-t border-line pt-4 sm:grid-cols-4" data-icu-fields>
                <x-ui.field label="GCS 3-15" name="form.gcs" for="vGcs"><x-ui.input type="number" min="3" max="15" wire:model="form.gcs" id="vGcs" /></x-ui.field>
                <x-ui.field label="Breathing support" name="form.respiratory_support" for="vSupport" class="col-span-2 sm:col-span-1">
                    <div wire:key="sel-form.respiratory_support-{{ $form['respiratory_support'] ?? '' }}">
                        <x-ui.select wire:model="form.respiratory_support" id="vSupport">
                            <option value="">Not recorded</option>
                            @foreach (App\Enums\RespiratorySupport::cases() as $s)
                                <option value="{{ $s->value }}">{{ $s->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="FiO2 %" name="form.fio2" for="vFio2"><x-ui.input type="number" min="21" max="100" wire:model="form.fio2" id="vFio2" /></x-ui.field>
                <x-ui.field label="PEEP" name="form.peep" for="vPeep"><x-ui.input type="number" min="0" max="30" wire:model="form.peep" id="vPeep" /></x-ui.field>
                <x-ui.field label="CVP" name="form.cvp" for="vCvp"><x-ui.input type="number" wire:model="form.cvp" id="vCvp" /></x-ui.field>
                <x-ui.field label="Intake ml" name="form.intake_ml" for="vIn"><x-ui.input type="number" min="0" wire:model="form.intake_ml" id="vIn" /></x-ui.field>
                <x-ui.field label="Output ml" name="form.output_ml" for="vOut"><x-ui.input type="number" min="0" wire:model="form.output_ml" id="vOut" /></x-ui.field>
            </div>
        @endif
        <x-ui.field label="Note (optional)" name="form.note" for="vNote"><x-ui.input wire:model="form.note" id="vNote" /></x-ui.field>
        <x-ui.error :messages="$errors->get('vitals')" />
        <div class="flex justify-end"><x-ui.button type="submit">Save vitals</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="vitals-strike" max-width="md">
    <form wire:submit="strike" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Strike out these vitals?</h2>
        <p class="text-sm text-ink-muted">They stay on the chart, crossed out, with your reason. Enter the right ones again.</p>
        <x-ui.field label="Why" name="strikeReason" for="vStrike"><x-ui.input wire:model="strikeReason" id="vStrike" placeholder="Wrong patient, typing error…" /></x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit" variant="secondary">Strike out</x-ui.button></div>
    </form>
</x-ui.modal>
