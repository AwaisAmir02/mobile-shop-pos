<?php

use App\Actions\Doctors;
use App\Actions\HealthSetup;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Department;
use App\Models\Doctor;
use App\Models\Employee;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** Health Setup › Doctors: each doctor's registration number, fee and share, and (hospitals) the departments. */
new class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $employeeId = '';
    public string $name = '';
    public string $phone = '';
    public string $departmentId = '';
    public string $specialty = '';
    public string $qualifications = '';
    public string $registrationNo = '';
    public string $fee = '';
    public string $share = '';
    public bool $active = true;

    public string $departmentName = '';

    public function openCreate(): void
    {
        $this->reset(['editingId', 'employeeId', 'name', 'phone', 'departmentId', 'specialty', 'qualifications', 'registrationNo', 'fee', 'share']);
        $this->active = true;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'doctor-form');
    }

    public function openEdit(int $id): void
    {
        $d = Doctor::with('employee')->findOrFail($id);
        $this->editingId = $d->id;
        $this->name = (string) $d->employee?->name;
        $this->departmentId = (string) $d->department_id;
        $this->specialty = (string) $d->specialty;
        $this->qualifications = (string) $d->qualifications;
        $this->registrationNo = (string) $d->registration_no;
        $this->fee = rtrim(rtrim((string) $d->consultation_fee, '0'), '.');
        $this->share = $d->share_percent === null ? '' : rtrim(rtrim((string) $d->share_percent, '0'), '.');
        $this->active = $d->is_active;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'doctor-form');
    }

    public function save(): void
    {
        $this->validate(['fee' => ['nullable', 'numeric', 'min:0'], 'share' => ['nullable', 'numeric', 'min:0', 'max:100']]);

        try {
            Doctors::save(Auth::user()->shop_id, [
                'employee_id' => $this->employeeId ?: null, 'name' => $this->name, 'phone' => $this->phone, 'department_id' => $this->departmentId ?: null,
                'specialty' => $this->specialty, 'qualifications' => $this->qualifications, 'registration_no' => $this->registrationNo,
                'consultation_fee' => $this->fee ?: 0, 'share_percent' => $this->share, 'is_active' => $this->active,
            ], $this->editingId ? Doctor::findOrFail($this->editingId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [['share_percent' => 'share', 'department_id' => 'departmentId', 'employee_id' => 'employeeId'][$k] ?? $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'doctor-form');
        $this->toastSuccess('Doctor saved.');
    }

    public function addDepartment(): void
    {
        try {
            HealthSetup::saveDepartment(Auth::user()->shop_id, $this->departmentName);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->departmentName = '';
        $this->toastSuccess('Department added.');
    }

    public function with(): array
    {
        return [
            'doctors' => Doctor::query()->with('employee:id,name,phone', 'department:id,name')->get()->sortBy(fn ($d) => $d->employee?->name)->values(),
            'staff' => Employee::query()->where('is_active', true)->whereNotIn('id', Doctor::query()->select('employee_id'))->orderBy('name')->get(['id', 'name']),
            'departments' => Department::query()->orderBy('name')->get(['id', 'name']),
            'departmentsOn' => Auth::user()->shop->usesTool(HealthTool::Departments),
        ];
    }
}; ?>

<div class="space-y-6">
    <x-ui.card class="p-5">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="font-semibold text-ink">Doctors</h3>
            <x-ui.button size="sm" wire:click="openCreate" data-add-doctor>Add doctor</x-ui.button>
        </div>
        @forelse ($doctors as $d)
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line py-2 text-sm last:border-0" wire:key="d-{{ $d->id }}">
                <span><strong>{{ $d->displayName() }}</strong> <span class="text-ink-faint">{{ implode(' · ', array_filter([$d->qualifications, $d->specialty, $d->registration_no ? 'Reg. '.$d->registration_no : null, $d->department?->name])) }}</span></span>
                <span class="flex items-center gap-3"><span>Rs {{ number_format((float) $d->consultation_fee) }}{{ $d->share_percent !== null ? ' · '.rtrim(rtrim((string) $d->share_percent, '0'), '.').'% share' : '' }}</span>
                    @unless ($d->is_active)<x-ui.badge>Inactive</x-ui.badge>@endunless
                    <x-ui.button size="sm" variant="ghost" wire:click="openEdit({{ $d->id }})">Edit</x-ui.button></span>
            </div>
        @empty
            <p class="text-sm text-ink-faint">No doctors yet. Add one to start booking.</p>
        @endforelse
        <p class="mt-3 text-xs text-ink-muted">A doctor's share is paid through Staff Earnings, from their consultations. Give a doctor a login on Team to let them write records.</p>
    </x-ui.card>

    @if ($departmentsOn)
        <x-ui.card class="p-5">
            <h3 class="mb-3 font-semibold text-ink">Departments</h3>
            <p class="mb-2 text-sm">{{ $departments->pluck('name')->join(', ') ?: 'None yet.' }}</p>
            <form wire:submit="addDepartment" class="flex gap-2">
                <x-ui.input wire:model="departmentName" placeholder="Medicine, Surgery, Gynae…" aria-label="Department name" />
                <x-ui.button size="sm" type="submit">Add</x-ui.button>
            </form>
            <x-ui.error :messages="$errors->get('departmentName')" />
        </x-ui.card>
    @endif

    <x-ui.modal name="doctor-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit doctor' : 'Add a doctor' }}</h2>
            @unless ($editingId)
                <x-ui.field label="From your staff" name="employeeId" for="docEmployee" help="Or leave it and type a new name.">
                    <x-ui.select wire:model.live="employeeId" id="docEmployee">
                        <option value="">A new staff member</option>
                        @foreach ($staff as $s)
                            <option value="{{ $s->id }}">{{ $s->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                @if ($employeeId === '')
                    <div class="grid grid-cols-2 gap-3">
                        <x-ui.field label="Name" name="name" for="docName"><x-ui.input wire:model="name" id="docName" /></x-ui.field>
                        <x-ui.field label="Mobile" name="phone" for="docPhone"><x-ui.input wire:model="phone" id="docPhone" /></x-ui.field>
                    </div>
                @endif
            @endunless
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Qualifications" name="qualifications" for="docQual"><x-ui.input wire:model="qualifications" id="docQual" placeholder="MBBS, FCPS" /></x-ui.field>
                <x-ui.field label="Specialty" name="specialty" for="docSpec"><x-ui.input wire:model="specialty" id="docSpec" /></x-ui.field>
                <x-ui.field label="PMDC registration no." name="registrationNo" for="docReg" help="Printed on prescriptions."><x-ui.input wire:model="registrationNo" id="docReg" /></x-ui.field>
                @if ($departmentsOn)
                    <x-ui.field label="Department" name="departmentId" for="docDept">
                        <x-ui.select wire:model="departmentId" id="docDept">
                            <option value="">—</option>
                            @foreach ($departments as $dep)
                                <option value="{{ $dep->id }}">{{ $dep->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
                <x-ui.field label="Consultation fee" name="fee" for="docFee"><x-ui.input type="number" step="1" min="0" wire:model="fee" id="docFee" /></x-ui.field>
                <x-ui.field label="Doctor's share %" name="share" for="docShare" help="Of their consultation fees. Empty for none."><x-ui.input type="number" step="0.01" min="0" max="100" wire:model="share" id="docShare" /></x-ui.field>
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="active" class="rounded border-line-strong"> Seeing patients</label>
            <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
