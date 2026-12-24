{{-- The staff, equipment and timings forms (catering.crew). --}}
@php($selectClass = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
@php($rowError = fn (string $key) => $errors->first($key))

<x-ui.modal name="catering-staff" max-width="2xl">
    <form wire:submit="saveStaff" class="space-y-3 p-6" data-staff-form>
        <h2 class="text-lg font-bold text-ink">Staff</h2>
        <p class="text-sm text-ink-muted">One of your staff, or a name for someone hired for the day. The cost is for your planning: it isn't posted anywhere.</p>
        @foreach ($staff as $i => $row)
            <div class="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-12" wire:key="staff-row-{{ $i }}">
                <select wire:model="staff.{{ $i }}.employee_id" aria-label="Staff member" class="{{ $selectClass }} sm:col-span-3">
                    <option value="">Hired for the day…</option>
                    @foreach ($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->name }}</option>@endforeach
                </select>
                <x-ui.input wire:model="staff.{{ $i }}.name" aria-label="Name" placeholder="Name" class="sm:col-span-3" />
                <x-ui.input wire:model="staff.{{ $i }}.role" aria-label="Role" placeholder="Waiter, cook…" class="sm:col-span-2" />
                <x-ui.input wire:model="staff.{{ $i }}.arrive_at" aria-label="Arrives" type="time" class="sm:col-span-2" />
                <div class="flex gap-1 sm:col-span-2">
                    <x-ui.input wire:model="staff.{{ $i }}.cost" aria-label="Cost" type="number" min="0" step="1" placeholder="Rs" />
                    <button type="button" wire:click="removeRow('staff', {{ $i }})" class="px-1 text-ink-faint hover:text-danger" aria-label="Remove">×</button>
                </div>
                @foreach (['employee_id', 'arrive_at', 'cost'] as $field)
                    @if ($rowError("staff.$i.$field"))<p class="text-xs text-danger sm:col-span-12">{{ $rowError("staff.$i.$field") }}</p>@endif
                @endforeach
            </div>
        @endforeach
        <x-ui.button type="button" size="sm" variant="ghost" wire:click="addStaff">Add someone</x-ui.button>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-staff' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="catering-equipment" max-width="2xl">
    <form wire:submit="saveEquipment" class="space-y-3 p-6" data-equipment-form>
        <h2 class="text-lg font-bold text-ink">Equipment</h2>
        <p class="text-sm text-ink-muted">What goes to the venue. Rented items say from whom; record what you pay for them under Expenses.</p>
        @foreach ($equipment as $i => $row)
            <div class="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-12" wire:key="eq-row-{{ $i }}">
                <x-ui.input wire:model="equipment.{{ $i }}.item" aria-label="Item" placeholder="Chafing dish" class="sm:col-span-4" />
                <x-ui.input wire:model="equipment.{{ $i }}.quantity" aria-label="Quantity" type="number" min="1" step="1" class="sm:col-span-1" />
                <select wire:model.live="equipment.{{ $i }}.source" aria-label="From" class="{{ $selectClass }} sm:col-span-2">
                    @foreach (\App\Enums\CateringEquipmentSource::cases() as $source)<option value="{{ $source->value }}">{{ $source->label() }}</option>@endforeach
                </select>
                <x-ui.input wire:model="equipment.{{ $i }}.supplier" aria-label="Rented from" placeholder="Rented from" class="sm:col-span-3"
                    :disabled="$row['source'] !== \App\Enums\CateringEquipmentSource::Rented->value" />
                <div class="flex gap-1 sm:col-span-2">
                    <x-ui.input wire:model="equipment.{{ $i }}.cost" aria-label="Cost" type="number" min="0" step="1" placeholder="Rs" />
                    <button type="button" wire:click="removeRow('equipment', {{ $i }})" class="px-1 text-ink-faint hover:text-danger" aria-label="Remove">×</button>
                </div>
                @foreach (['quantity', 'cost'] as $field)
                    @if ($rowError("equipment.$i.$field"))<p class="text-xs text-danger sm:col-span-12">{{ $rowError("equipment.$i.$field") }}</p>@endif
                @endforeach
            </div>
        @endforeach
        <x-ui.button type="button" size="sm" variant="ghost" wire:click="addEquipment">Add an item</x-ui.button>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-equipment' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="catering-schedule" max-width="lg">
    <form wire:submit="saveSchedule" class="space-y-3 p-6" data-schedule-form>
        <h2 class="text-lg font-bold text-ink">Timings</h2>
        @foreach ($schedule as $i => $row)
            <div class="flex gap-2" wire:key="step-row-{{ $i }}">
                <x-ui.input wire:model="schedule.{{ $i }}.time" aria-label="Time" type="time" class="w-32" />
                <x-ui.input wire:model="schedule.{{ $i }}.what" aria-label="What" placeholder="Leave the kitchen" />
                <button type="button" wire:click="removeRow('schedule', {{ $i }})" class="px-1 text-ink-faint hover:text-danger" aria-label="Remove">×</button>
            </div>
            @if ($rowError("schedule.$i.time"))<p class="text-xs text-danger">{{ $rowError("schedule.$i.time") }}</p>@endif
        @endforeach
        <x-ui.button type="button" size="sm" variant="ghost" wire:click="addStep">Add a time</x-ui.button>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'catering-schedule' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>
