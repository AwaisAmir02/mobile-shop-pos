<?php

use App\Actions\BloodDonors;
use App\Actions\Patients;
use App\Enums\BloodComponent;
use App\Enums\BloodGroup;
use App\Enums\DonationKind;
use App\Enums\ScreeningResult;
use App\Enums\TtiMarker;
use App\Livewire\Concerns\Toasts;
use App\Models\BloodDonation;
use App\Models\BloodDonor;
use App\Models\Patient;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Donations: taking one from an eligible donor after the checks, then the
 * bag's grouping and infection screening, which release its units onto the
 * shelf or discard them. Donations still waiting for either come first.
 */
new #[Layout('layouts.app')] #[Title('Blood Donations')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(as: 'donor', except: null)]
    public ?int $forDonor = null;

    public ?int $donorId = null;
    public string $donorSearch = '';
    /** @var array<string, string> */
    public array $form = [];
    /** @var list<string> */
    public array $components = [];
    public string $patientSearch = '';

    public ?int $donationId = null;
    public string $group = '';
    /** @var array<string, string> */
    public array $results = [];

    public function mount(): void
    {
        if ($this->forDonor !== null) {
            $this->openCollect($this->forDonor);
            $this->forDonor = null;
        }
    }

    public function openCollect(?int $donorId = null): void
    {
        $this->donorId = $donorId !== null ? BloodDonor::findOrFail($donorId)->id : null;
        $this->donorSearch = '';
        $this->patientSearch = '';
        $this->form = ['kind' => DonationKind::Voluntary->value, 'for_patient_id' => '', 'collected_at' => now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i'),
            'weight_kg' => '', 'hb' => '', 'bp_systolic' => '', 'bp_diastolic' => '', 'pulse' => '', 'volume_ml' => '450', 'donor_reaction' => ''];
        $this->components = [BloodComponent::WholeBlood->value];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-collect');
    }

    public function chooseDonor(int $id): void
    {
        $this->donorId = BloodDonor::findOrFail($id)->id;
        $this->donorSearch = '';
    }

    public function choosePatient(int $id): void
    {
        $patient = Patient::findOrFail($id);
        abort_unless(PatientScope::allows(Auth::user(), $patient), 404);
        $this->form['for_patient_id'] = (string) $patient->id;
        $this->patientSearch = '';
    }

    public function collect(): void
    {
        if ($this->donorId === null) {
            $this->addError('donor', 'Choose the donor.');

            return;
        }

        try {
            $donation = BloodDonors::collect(BloodDonor::findOrFail($this->donorId), array_merge($this->form, ['for_patient_id' => $this->form['for_patient_id'] ?: null]),
                array_map(fn ($c) => BloodComponent::from($c), $this->components), Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, ['donor', 'components'], true) ? $k : 'form.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-collect');
        $this->toastSuccess($donation->donation_no.' taken. Group and screen it before its units can go out.');
    }

    public function openTest(int $id, string $modal): void
    {
        $donation = BloodDonation::findOrFail($id);
        $this->donationId = $donation->id;
        $this->group = (string) ($donation->blood_group?->value ?? $donation->donor?->blood_group?->value);
        $this->results = collect(TtiMarker::cases())->mapWithKeys(fn ($m) => [$m->value => ''])->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: $modal);
    }

    public function saveGroup(): void
    {
        $group = BloodGroup::tryFrom($this->group);

        if ($group === null) {
            $this->addError('group', 'Choose the group.');

            return;
        }

        $this->attempt(fn () => BloodDonors::group(BloodDonation::findOrFail($this->donationId), $group, Auth::user()), 'Grouped.', 'bb-group');
    }

    public function saveScreen(): void
    {
        $this->attempt(fn () => BloodDonors::screen(BloodDonation::findOrFail($this->donationId), $this->results, Auth::user()), 'Screening recorded.', 'bb-screen');
    }

    protected function attempt(callable $action, string $message, string $modal): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: $modal);
        $this->toastSuccess($message);
    }

    public function with(): array
    {
        $user = Auth::user();
        $typed = trim($this->donorSearch);
        $patientTyped = trim($this->patientSearch);
        $donor = $this->donorId ? BloodDonor::find($this->donorId) : null;

        return [
            'donations' => BloodDonation::query()->with('donor:id,name,donor_no', 'forPatient:id,name')
                ->orderByRaw("screening = 'pending' desc")->latest('collected_at')->paginate(25),
            'donorMatches' => mb_strlen($typed) >= 2
                ? BloodDonor::query()->where(fn ($q) => $q->where('name', 'like', '%'.$typed.'%')->orWhere('donor_no', $typed)->orWhere('phone', 'like', '%'.$typed.'%'))
                    ->orderBy('name')->limit(6)->get(['id', 'name', 'donor_no', 'blood_group'])
                : collect(),
            'donor' => $donor,
            'ineligible' => $donor ? BloodDonors::ineligibility($donor, now()) : null,
            'patientMatches' => mb_strlen($patientTyped) >= 2
                ? PatientScope::apply(Patients::search($user->shop_id, $patientTyped), $user)->orderBy('name')->limit(6)->get(['patients.id', 'name', 'mr_no'])
                : collect(),
            'forPatient' => ($this->form['for_patient_id'] ?? '') !== '' ? Patient::find((int) $this->form['for_patient_id'], ['id', 'name', 'mr_no']) : null,
            'testing' => $this->donationId ? BloodDonation::with('donor:id,name')->find($this->donationId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Take a donation, then group and screen it before its units go on the shelf.">Donations</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="blood-bank" />

    <div class="mb-4 flex justify-end">
        <x-ui.button wire:click="openCollect" data-take-donation>Take a donation</x-ui.button>
    </div>

    @if ($donations->isEmpty())
        <x-ui.empty-state title="No donations yet" description="Register the donor, then take their donation here." />
    @else
        <x-ui.table :headers="['Donation', 'Donor', 'Group', 'Screening', '']" stack data-donations>
            @foreach ($donations as $d)
                <x-ui.table-row wire:key="d-{{ $d->id }}">
                    <x-ui.table-cell label="Donation" primary>
                        <span class="font-semibold">{{ $d->donation_no }}</span>
                        <span class="block text-xs text-ink-faint">{{ $d->collected_at->timezone(DoseSchedule::TIMEZONE)->format('d M Y g:i A') }} · {{ $d->volume_ml }} ml</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Donor">
                        {{ $d->donor?->name }} <span class="text-xs text-ink-faint">{{ $d->donor?->donor_no }}</span>
                        <span class="block text-xs text-ink-faint">{{ $d->kind->label() }}{{ $d->forPatient ? ': '.$d->forPatient->name : '' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Group">{{ $d->blood_group?->label() ?? 'Not grouped' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Screening"><x-ui.badge :variant="$d->screening->badge()">{{ $d->screening->label() }}</x-ui.badge></x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        @if ($d->screening === ScreeningResult::Pending)
                            <x-ui.button size="sm" variant="secondary" wire:click="openTest({{ $d->id }}, 'bb-group')" data-group-donation>Group</x-ui.button>
                            @if ($d->blood_group)
                                <x-ui.button size="sm" wire:click="openTest({{ $d->id }}, 'bb-screen')" data-screen-donation>Screen</x-ui.button>
                            @endif
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $donations->links() }}</div>
    @endif

    @include('livewire.blood-bank.partials.donation-modals')
</div>
