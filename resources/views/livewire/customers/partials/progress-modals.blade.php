{{-- The add/edit forms for a set of measurements and for a workout plan. --}}
<x-ui.modal name="body-measurement" max-width="lg">
    <form wire:submit="saveMeasurement" class="space-y-4 p-6" data-measurement-form>
        <h2 class="text-lg font-bold text-ink">{{ $measurementId ? 'Edit measurements' : 'New measurements' }}</h2>
        <x-ui.field label="Date" name="measure.measured_on" for="bmDate"><x-ui.input type="date" wire:model="measure.measured_on" id="bmDate" /></x-ui.field>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            @foreach ($fields as $field => [$label, $unit])
                <x-ui.field :label="$label.' ('.$unit.')'" :name="'measure.'.$field" :for="'bm-'.$field">
                    <x-ui.input type="number" step="0.1" min="0" inputmode="decimal" wire:model="measure.{{ $field }}" :id="'bm-'.$field" />
                </x-ui.field>
            @endforeach
        </div>
        <x-ui.field label="Note" name="measure.note" for="bmNote" help="Optional, e.g. after a week off"><x-ui.input wire:model="measure.note" id="bmNote" maxlength="500" /></x-ui.field>
        <div class="flex items-center justify-between gap-3">
            @if ($measurementId)
                <x-ui.button type="button" variant="ghost" wire:click="deleteMeasurement({{ $measurementId }})" wire:confirm="Remove these measurements?"
                    x-on:click="$dispatch('close-modal', { name: 'body-measurement' })">Remove</x-ui.button>
            @else
                <span></span>
            @endif
            <div class="flex gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'body-measurement' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="workout-plan" max-width="lg">
    <form wire:submit="savePlan" class="space-y-4 p-6" data-plan-form>
        <h2 class="text-lg font-bold text-ink">{{ $planId ? 'Edit plan' : 'New plan' }}</h2>
        <x-ui.field label="Title" name="plan.title" for="wpTitle" help="e.g. Fat loss, 3 days a week"><x-ui.input wire:model="plan.title" id="wpTitle" maxlength="120" /></x-ui.field>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Starts" name="plan.starts_on" for="wpStarts"><x-ui.input type="date" wire:model="plan.starts_on" id="wpStarts" /></x-ui.field>
            <x-ui.field label="Trainer" name="plan.employee_id" for="wpTrainer">
                <div wire:key="wp-trainer-{{ $planId }}-{{ $plan['employee_id'] ?? '' }}">
                    <x-ui.select wire:model="plan.employee_id" id="wpTrainer">
                        <option value="">None</option>
                        @foreach ($trainers as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
        </div>
        <x-ui.field label="Workout" name="plan.workout" for="wpWorkout" help="Days, exercises, sets and reps, as you would write them">
            <textarea wire:model="plan.workout" id="wpWorkout" rows="7" maxlength="5000"
                class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
        </x-ui.field>
        <x-ui.field label="Diet" name="plan.diet" for="wpDiet" help="Optional"><textarea wire:model="plan.diet" id="wpDiet" rows="3" maxlength="3000"
                class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
        <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'workout-plan' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
    </form>
</x-ui.modal>
