{{-- Staff leave modals: record leave, reject, a leave type, an allowance. --}}
<x-ui.modal name="leave-request" max-width="md">
    <form wire:submit="saveRequest" class="space-y-4 p-6" data-leave-form>
        <h2 class="text-lg font-bold text-ink">Record leave</h2>
        <x-ui.field label="Staff" name="employeeId" for="lvStaff">
            <div wire:key="sel-employeeId-{{ $employeeId }}">
                <x-ui.select wire:model="employeeId" id="lvStaff">
                    <option value="">Choose</option>
                    @foreach ($staff as $e)
                        <option value="{{ $e->id }}">{{ $e->name }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.field>
        @include('livewire.leave.partials.request-fields', ['leaveTypes' => $types->where('is_active', true)])
        <x-ui.error :messages="$errors->get('employee')" />
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="leave-reject" max-width="sm">
    <form wire:submit="reject" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Reject {{ $deciding?->employee?->name }}'s leave</h2>
        <x-ui.field label="Why (optional)" name="note" for="lvNote"><x-ui.input wire:model="note" id="lvNote" /></x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit" variant="danger">Reject</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="leave-type" max-width="sm">
    <form wire:submit="saveType" class="space-y-4 p-6" data-leave-type-form>
        <h2 class="text-lg font-bold text-ink">{{ $typeId ? 'Edit leave type' : 'Add a leave type' }}</h2>
        <x-ui.field label="Name" name="typeForm.name" for="ltName"><x-ui.input wire:model="typeForm.name" id="ltName" placeholder="Annual" /></x-ui.field>
        <x-ui.field label="Days a year" name="typeForm.days_per_year" for="ltDays" help="Blank for no limit">
            <x-ui.input type="number" step="0.5" min="0.5" wire:model="typeForm.days_per_year" id="ltDays" />
        </x-ui.field>
        <x-ui.checkbox wire:model="typeForm.is_paid" label="Paid leave (counts as a day worked on a daily wage)" />
        <x-ui.checkbox wire:model="typeForm.is_active" label="In use" />
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="leave-allowance" max-width="sm">
    <form wire:submit="saveAllowance" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Allowance for {{ $year }}</h2>
        <x-ui.field label="Days this year" name="allowance" for="laDays" help="Blank goes back to the leave type's own days">
            <x-ui.input type="number" step="0.5" min="0" wire:model="allowance" id="laDays" />
        </x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>
