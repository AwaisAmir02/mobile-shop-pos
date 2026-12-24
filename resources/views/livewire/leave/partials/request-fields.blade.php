{{-- A leave request's fields (leave.index and leave.mine), bound to form.*; $leaveTypes are the types in use. --}}
<x-ui.field label="Leave" name="form.leave_type_id" for="lvType">
    <div wire:key="sel-form.leave_type_id-{{ $form['leave_type_id'] ?? '' }}">
        <x-ui.select wire:model="form.leave_type_id" id="lvType">
            @foreach ($leaveTypes as $t)
                <option value="{{ $t->id }}">{{ $t->name }}{{ $t->is_paid ? '' : ' (unpaid)' }}</option>
            @endforeach
        </x-ui.select>
    </div>
</x-ui.field>
<div class="grid gap-3 sm:grid-cols-2">
    <x-ui.field label="From" name="form.from_date" for="lvFrom"><x-ui.input type="date" wire:model="form.from_date" id="lvFrom" /></x-ui.field>
    @unless ($form['half_day'] ?? false)
        <x-ui.field label="To" name="form.to_date" for="lvTo" help="Blank for one day"><x-ui.input type="date" wire:model="form.to_date" id="lvTo" /></x-ui.field>
    @endunless
</div>
<x-ui.checkbox wire:model.live="form.half_day" label="Half a day" />
<x-ui.error :messages="$errors->get('form.half_day')" />
<x-ui.field label="Reason (optional)" name="form.reason" for="lvReason"><x-ui.input wire:model="form.reason" id="lvReason" /></x-ui.field>
