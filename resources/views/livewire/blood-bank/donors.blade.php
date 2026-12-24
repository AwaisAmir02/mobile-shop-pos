<?php

use App\Actions\BloodDonors;
use App\Enums\AccessAction;
use App\Enums\BloodGroup;
use App\Enums\Gender;
use App\Livewire\Concerns\Toasts;
use App\Models\BloodDonor;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The donor register: who may give, their recorded group and any deferral.
 * Opening a donor's details (CNIC, deferral reason) is logged; the list shows
 * only name, number, group and whether they can give today.
 */
new #[Layout('layouts.app')] #[Title('Blood Donors')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(except: '')]
    public string $search = '';

    public ?int $editingId = null;
    /** @var array<string, string> */
    public array $form = [];

    public ?int $deferId = null;
    public string $deferUntil = '';
    public bool $deferPermanently = false;
    public string $deferReason = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openForm(?int $id = null): void
    {
        $donor = $id !== null ? BloodDonor::findOrFail($id) : null;
        $this->editingId = $donor?->id;
        $this->form = [
            'name' => (string) $donor?->name,
            'cnic' => (string) $donor?->cnic,
            'phone' => (string) $donor?->phone,
            'gender' => (string) ($donor?->gender?->value ?? Gender::Male->value),
            'date_of_birth' => (string) $donor?->date_of_birth?->toDateString(),
            'blood_group' => (string) $donor?->blood_group?->value,
        ];

        if ($donor !== null) {
            AuditTrail::record($donor, AccessAction::Viewed, null, Auth::user());
        }

        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-donor');
    }

    public function save(): void
    {
        $donor = $this->editingId !== null ? BloodDonor::findOrFail($this->editingId) : null;

        try {
            $saved = BloodDonors::save(Auth::user()->shop_id, $this->form, Auth::user(), $donor);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-donor');
        $this->toastSuccess($donor === null ? $saved->donor_no.' registered.' : 'Donor saved.');
    }

    public function openDefer(int $id): void
    {
        $this->deferId = BloodDonor::findOrFail($id)->id;
        $this->deferUntil = '';
        $this->deferPermanently = false;
        $this->deferReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-defer');
    }

    public function defer(): void
    {
        try {
            BloodDonors::defer(BloodDonor::findOrFail($this->deferId), $this->deferUntil ?: null, $this->deferPermanently, $this->deferReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-defer');
        $this->toastSuccess('Donor deferred.');
    }

    public function with(): array
    {
        $typed = trim($this->search);

        return [
            'donors' => BloodDonor::query()
                ->when($typed !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$typed.'%')
                    ->orWhere('donor_no', $typed)->orWhere('phone', 'like', '%'.$typed.'%')))
                ->withMax('donations', 'collected_at')
                ->orderBy('name')->paginate(25),
            'deferring' => $this->deferId ? BloodDonor::find($this->deferId, ['id', 'name']) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Who may give blood: their group, last donation and any deferral.">Donors</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="blood-bank" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="w-full sm:w-72"><x-ui.input wire:model.live.debounce.300ms="search" placeholder="Name, donor no. or phone" aria-label="Search donors" /></div>
        <x-ui.button wire:click="openForm" data-new-donor>Register a donor</x-ui.button>
    </div>

    @if ($donors->isEmpty())
        <x-ui.empty-state title="{{ $search === '' ? 'No donors yet' : 'No donor matches' }}"
            description="Register each donor once; their donations are kept under them." />
    @else
        <x-ui.table :headers="['Donor', 'Group', 'Last gave', 'Today', '']" stack data-donors>
            @foreach ($donors as $d)
                @php($why = BloodDonors::ineligibility($d, now()))
                <x-ui.table-row wire:key="dn-{{ $d->id }}">
                    <x-ui.table-cell label="Donor" primary>
                        <span class="font-semibold">{{ $d->name }}</span>
                        <span class="block text-xs text-ink-faint">{{ $d->donor_no }} · {{ $d->gender?->personLabel() }}{{ $d->age() !== null ? ', '.$d->age() : '' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Group">{{ $d->blood_group?->label() ?? 'Not known' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Last gave">
                        {{ $d->donations_max_collected_at ? Carbon::parse($d->donations_max_collected_at)->timezone(DoseSchedule::TIMEZONE)->format('d M Y') : 'Never' }}
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Today">
                        @if ($why === null)
                            <x-ui.badge variant="success">Can give</x-ui.badge>
                        @else
                            <x-ui.badge variant="warning" data-cannot-give>Cannot give</x-ui.badge>
                            <span class="block text-xs text-ink-faint">{{ $why }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        @if ($why === null)
                            <x-ui.button size="sm" :href="route('blood-bank.donations', ['donor' => $d->id])" wire:navigate data-take-from>Take donation</x-ui.button>
                        @endif
                        <x-ui.button size="sm" variant="secondary" wire:click="openForm({{ $d->id }})">Open</x-ui.button>
                        @unless ($d->deferred_permanently)
                            <x-ui.button size="sm" variant="ghost" wire:click="openDefer({{ $d->id }})" data-defer>Defer</x-ui.button>
                        @endunless
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $donors->links() }}</div>
    @endif

    <x-ui.modal name="bb-donor" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-donor-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Donor' : 'Register a donor' }}</h2>
            <x-ui.field label="Name" name="form.name" for="dnName"><x-ui.input wire:model="form.name" id="dnName" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="CNIC" name="form.cnic" for="dnCnic" help="Kept encrypted."><x-ui.input wire:model="form.cnic" id="dnCnic" placeholder="35202-1234567-1" /></x-ui.field>
                <x-ui.field label="Phone" name="form.phone" for="dnPhone"><x-ui.input wire:model="form.phone" id="dnPhone" /></x-ui.field>
                <x-ui.field label="Sex" name="form.gender" for="dnGender">
                    <div wire:key="sel-form.gender-{{ $form['gender'] ?? '' }}">
                        <x-ui.select wire:model="form.gender" id="dnGender">
                            @foreach (Gender::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->personLabel() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Date of birth" name="form.date_of_birth" for="dnDob"><x-ui.input type="date" wire:model="form.date_of_birth" id="dnDob" /></x-ui.field>
                <x-ui.field label="Blood group" name="form.blood_group" for="dnGroup" help="From a previous grouping; the donation is grouped again.">
                    <div wire:key="sel-form.blood_group-{{ $form['blood_group'] ?? '' }}">
                        <x-ui.select wire:model="form.blood_group" id="dnGroup">
                            <option value="">Not known</option>
                            @foreach (BloodGroup::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="bb-defer" max-width="md">
        <form wire:submit="defer" class="space-y-4 p-6" data-defer-form>
            <h2 class="text-lg font-bold text-ink">Defer {{ $deferring?->name }}</h2>
            <x-ui.checkbox wire:model.live="deferPermanently" label="For good (a reactive screen, a condition that bars donation)" />
            @unless ($deferPermanently)
                <x-ui.field label="Until" name="deferUntil" for="dfUntil"><x-ui.input type="date" wire:model="deferUntil" id="dfUntil" /></x-ui.field>
            @endunless
            <x-ui.field label="Reason" name="deferReason" for="dfReason" help="Kept encrypted; seen only on the clinical side.">
                <x-ui.input wire:model="deferReason" id="dfReason" />
            </x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit" variant="danger">Defer</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
