@props(['classes'])
@use('App\Enums\Gender')

{{-- The child a school's admission enquiry is for, on the Enquiries form (App\Livewire\Concerns\TakesAdmissionEnquiries). --}}
<fieldset class="grid gap-3 rounded-xl border border-line p-3 sm:grid-cols-2" data-admission-fields>
    <legend class="px-1 text-sm font-semibold text-ink">The child</legend>
    <x-ui.field label="Child's name" name="studentName" for="enqStudentName" help="Optional"><x-ui.input wire:model="studentName" id="enqStudentName" /></x-ui.field>
    <x-ui.field label="Class applying for" name="schoolClassId" for="enqClass" help="Optional">
        <select wire:model="schoolClassId" id="enqClass" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            <option value="">Not known yet</option>
            @foreach ($classes as $class)
                <option value="{{ $class->id }}">{{ $class->name }}</option>
            @endforeach
        </select>
    </x-ui.field>
    <x-ui.field label="Date of birth" name="studentDob" for="enqStudentDob" help="Optional"><x-ui.input wire:model="studentDob" id="enqStudentDob" type="date" /></x-ui.field>
    <x-ui.field label="Boy or girl" name="studentGender" for="enqStudentGender" help="Optional">
        <select wire:model="studentGender" id="enqStudentGender" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            <option value="">—</option>
            @foreach (Gender::cases() as $gender)
                <option value="{{ $gender->value }}">{{ $gender->label() }}</option>
            @endforeach
        </select>
    </x-ui.field>
</fieldset>
