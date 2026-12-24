{{-- The Classes screen's modals: class, section, section subjects, subject, teachers. --}}
<x-ui.modal name="class-form" max-width="sm">
    <form wire:submit="saveClass" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">{{ $classId ? 'Rename class' : 'Add a class' }}</h2>
        <x-ui.field label="Class name" name="className" for="className">
            <x-ui.input wire:model="className" id="className" placeholder="Class 5, FSc Pre-Medical, MDCAT…" />
        </x-ui.field>
        @unless ($classId)
            <x-ui.field label="Sections" name="sectionNames" for="sectionNames" help="Optional, e.g. A, B, C. Leave blank for one.">
                <x-ui.input wire:model="sectionNames" id="sectionNames" />
            </x-ui.field>
        @endunless
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'class-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="section-form" max-width="sm">
    <form wire:submit="addSection" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Add a section</h2>
        <x-ui.field label="Section name" name="sectionName" for="sectionName">
            <x-ui.input wire:model="sectionName" id="sectionName" placeholder="B, Blue, Evening…" />
        </x-ui.field>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'section-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Add</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="subjects-form" max-width="2xl">
    <form wire:submit="saveSubjects" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Subjects of {{ $subjectsSection?->label() }}</h2>
        <p class="text-sm text-ink-muted">
            Tick what this section studies and who teaches each. A teacher limited to their own classes enters marks only for their subjects.
            The share % counts only if Fee Setup shares class tuition with teachers.
        </p>
        @if ($subjects->isEmpty())
            <p class="text-sm text-ink-faint">No subjects yet. Use Add Subject first.</p>
        @else
            <div class="divide-y divide-line">
                @foreach ($subjects as $subject)
                    @php($taught = (bool) ($sectionSubjects[$subject->id]['on'] ?? false))
                    <div class="grid items-center gap-2 py-2 sm:grid-cols-[1fr_14rem_7rem]" wire:key="ss-{{ $subjectsSectionId }}-{{ $subject->id }}">
                        <x-ui.checkbox wire:model.live="sectionSubjects.{{ $subject->id }}.on" value="1" :label="$subject->name" />
                        <x-ui.select wire:model="sectionSubjects.{{ $subject->id }}.employee_id" aria-label="Teacher of {{ $subject->name }}" :disabled="! $taught">
                            <option value="">No teacher yet</option>
                            @foreach ($employees as $employee)
                                <option value="{{ $employee->id }}">{{ $employee->name }}</option>
                            @endforeach
                        </x-ui.select>
                        <x-ui.input wire:model="sectionSubjects.{{ $subject->id }}.share_percent" type="number" min="0" max="100" step="0.01"
                            placeholder="Share %" aria-label="Share % for {{ $subject->name }}" :disabled="! $taught" />
                        <x-ui.error :messages="$errors->get('subjects.'.$subject->id)" class="sm:col-span-3" />
                    </div>
                @endforeach
            </div>
        @endif
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'subjects-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="subject-form" max-width="sm">
    <form wire:submit="saveSubject" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">{{ $subjectId ? 'Edit subject' : 'Add a subject' }}</h2>
        <x-ui.field label="Subject" name="subjectName" for="subjectName">
            <x-ui.input wire:model="subjectName" id="subjectName" placeholder="English, Physics, Nazra…" />
        </x-ui.field>
        <x-ui.field label="Pass mark %" name="subjectPass" for="subjectPass" help="Of each paper's total, unless a paper says otherwise.">
            <x-ui.input wire:model="subjectPass" id="subjectPass" type="number" min="0" max="100" step="0.01" />
        </x-ui.field>
        @if ($semestersOn)
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Course code" name="subjectCode" for="subjectCode" help="Optional, e.g. CS-101">
                    <x-ui.input wire:model="subjectCode" id="subjectCode" />
                </x-ui.field>
                <x-ui.field label="Credit hours" name="subjectCredits" for="subjectCredits" help="For semester courses">
                    <x-ui.input wire:model="subjectCredits" id="subjectCredits" type="number" min="0" max="12" step="0.5" />
                </x-ui.field>
            </div>
        @endif
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'subject-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>

<x-ui.modal name="teachers-form" max-width="sm">
    <form wire:submit="saveTeachers" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Teachers of {{ $teachersSection?->label() }}</h2>
        <p class="text-sm text-ink-muted">
            Staff come from Payroll. A teacher whose role is "Only their own classes" sees just the classes ticked here, once their staff record is linked to their login.
        </p>
        <div class="space-y-2">
            @forelse ($employees as $employee)
                <x-ui.checkbox wire:model="teacherIds" value="{{ $employee->id }}"
                    :label="$employee->name.($employee->designation ? ' · '.$employee->designation : '').($employee->user_id ? '' : ' (no login linked)')" />
            @empty
                <p class="text-sm text-ink-faint">No staff yet. Add them under Payroll → Employees.</p>
            @endforelse
        </div>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'teachers-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>
