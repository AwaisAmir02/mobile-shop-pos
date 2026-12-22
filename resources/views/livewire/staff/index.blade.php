<?php

use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Staff (Services group): the people who do the work, so a bill line, a
 * booking or a job can say who. The same records as Payroll's employees, but
 * this screen never shows pay; a shop without Payroll can still list its
 * staff here. Who takes bookings decides the columns on the day calendar.
 * An agency (CompanyTool::Projects) lists who works on its projects: no
 * bookings or commission, and which login is whose, since a person logs
 * their own hours through it (Payroll sets the same link).
 */
new #[Layout('layouts.app')] #[Title('Staff')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $name = '';
    public string $phone = '';
    public string $designation = '';
    public bool $takesAppointments = true;
    public bool $isActive = true;
    /** An agency's: the login this person signs in with. */
    public string $userId = '';

    protected function forProjects(): bool
    {
        return auth()->user()->shop->usesTool(\App\Enums\CompanyTool::Projects);
    }

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function open(?int $id = null): void
    {
        $this->resetErrorBag();
        $employee = $id ? Employee::findOrFail($id) : null;
        $this->editingId = $employee?->id;
        $this->name = $employee?->name ?? '';
        $this->phone = $employee?->phone ?? '';
        $this->designation = $employee?->designation ?? '';
        $this->takesAppointments = $employee?->takes_appointments ?? true;
        $this->isActive = $employee?->is_active ?? true;
        $this->userId = (string) ($employee?->user_id ?? '');
        $this->dispatch('open-modal', name: 'staff-form');
    }

    public function save(): void
    {
        $this->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'], 'designation' => ['nullable', 'string', 'max:100']]);
        $attributes = ['name' => trim($this->name), 'phone' => $this->phone ?: null, 'designation' => $this->designation ?: null, 'takes_appointments' => $this->takesAppointments, 'is_active' => $this->isActive];

        if ($this->forProjects()) {
            $this->validate(
                ['userId' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('users', 'id')->where('shop_id', auth()->user()->shop_id), \Illuminate\Validation\Rule::unique('employees', 'user_id')->ignore($this->editingId)]],
                ['userId.unique' => 'That login is already linked to someone else.'],
                ['userId' => 'login'],
            );
            $attributes['user_id'] = $this->userId !== '' ? (int) $this->userId : null;
            unset($attributes['takes_appointments']);
        }

        if ($this->editingId) {
            Employee::findOrFail($this->editingId)->update($attributes);
        } else {
            Employee::create($attributes + ['rate' => 0, 'joined_on' => now('Asia/Karachi')->toDateString()]);
        }

        $this->dispatch('close-modal', name: 'staff-form');
        $this->toastSuccess('Saved.');
    }

    public function with(): array
    {
        $forProjects = $this->forProjects();

        return [
            'staff' => Employee::query()->with('user')->orderByDesc('is_active')->orderBy('name')->get(),
            'forProjects' => $forProjects,
            'logins' => $forProjects ? \App\Models\User::query()->where('shop_id', auth()->user()->shop_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="auth()->user()->shop->usesTool(\App\Enums\CompanyTool::Projects) ? 'Who works on your projects' : 'Who does the work: shown on bills, bookings and job cards, and paid commission'">Staff</x-ui.page-header>
    </x-slot>

    <x-ui.card :padding="false">
        <x-slot name="actions">
            @if (auth()->user()->shop->usesTool(\App\Enums\ServiceTradeTool::StaffAttendance))
                <x-ui.button size="sm" variant="secondary" href="{{ route('staff-attendance.index') }}" wire:navigate>Attendance</x-ui.button>
            @endif
            @unless ($forProjects)
                <x-ui.button size="sm" variant="secondary" href="{{ route('staff-earnings.index') }}" wire:navigate>Commission</x-ui.button>
            @endunless
            <x-ui.button size="sm" wire:click="open" data-new-staff>Add Staff</x-ui.button>
        </x-slot>
        @if ($staff->isEmpty())
            <p class="px-5 py-8 text-center text-sm text-ink-faint">No staff yet.</p>
        @else
            <x-ui.table :headers="['Name', 'Role', 'Phone', $forProjects ? 'Login' : 'Bookings', '']">
                @foreach ($staff as $person)
                    <tr wire:key="staff-{{ $person->id }}">
                        <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $person->name }}@if (! $person->is_active) <x-ui.badge>Left</x-ui.badge>@endif</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $person->designation }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $person->phone }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $forProjects ? ($person->user?->name ?? 'No login') : ($person->takes_appointments ? 'Takes bookings' : '—') }}</td>
                        <td class="px-4 py-2.5 text-right"><x-ui.button size="sm" variant="secondary" wire:click="open({{ $person->id }})">Edit</x-ui.button></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    </x-ui.card>

    <x-ui.modal name="staff-form" max-width="md">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit Staff' : 'Add Staff' }}</h2>
            <x-ui.field label="Name" name="name" for="staffName"><x-ui.input wire:model="name" id="staffName" /></x-ui.field>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Role" name="designation" for="staffRole"><x-ui.input wire:model="designation" id="staffRole" :placeholder="$forProjects ? 'Developer, Designer, Account manager' : 'Stylist, Trainer, Technician'" /></x-ui.field>
                <x-ui.field label="Phone" name="phone" for="staffPhone"><x-ui.input wire:model="phone" id="staffPhone" /></x-ui.field>
            </div>
            @if ($forProjects)
                <x-ui.field label="Login" name="userId" for="staffLogin" help="Lets them log their own hours. Add their login under Team first.">
                    <select wire:model="userId" id="staffLogin" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">No login</option>
                        @foreach ($logins as $login)
                            <option value="{{ $login->id }}">{{ $login->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @else
                <x-ui.checkbox wire:model="takesAppointments" label="Takes bookings (a column on the calendar)" />
            @endif
            <x-ui.checkbox wire:model="isActive" label="Still working here" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'staff-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
