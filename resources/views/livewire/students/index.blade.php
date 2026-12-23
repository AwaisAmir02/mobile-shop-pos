<?php

use App\Actions\AdmissionForm;
use App\Actions\Enquiries;
use App\Actions\Students;
use App\Enums\FeeFrequency;
use App\Enums\Gender;
use App\Enums\StudentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassFee;
use App\Models\ClassSection;
use App\Models\Customer;
use App\Models\FeeHead;
use App\Models\Student;
use App\Support\ClassScope;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * Students (Education group): who is studying, in which class, and their
 * family. Admit puts a child into a family (a new one from the parent's name
 * and phone, or the family of a brother or sister already here), and can put
 * one-off fees (admission…) on the family's next voucher. A teacher whose
 * role is limited to their own classes sees only those (ClassScope).
 */
new #[Layout('layouts.app')] #[Title('Students')] class extends Component
{
    use Toasts, WithFileUploads;

    #[Url(except: '')]
    public string $section = '';

    #[Url(except: 'active')]
    public string $status = 'active';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public ?int $editingId = null;
    public string $name = '';
    public string $gender = '';
    public string $dateOfBirth = '';
    public string $classSectionId = '';
    public string $rollNo = '';
    public string $admittedOn = '';
    public string $concession = '';
    public $photo = null;
    /** @var array<int, string> fee head id => own amount */
    public array $feeOverrides = [];
    /** @var list<int> */
    public array $oneOffs = [];

    public string $familyMode = 'new';
    public string $familyName = '';
    public string $familyPhone = '';
    public string $relation = 'Father';
    public string $familySearch = '';
    public ?int $familyId = null;

    public ?int $leavingId = null;
    public string $leftOn = '';
    public string $leftReason = '';

    public string $promoteFrom = '';
    public string $promoteTo = '';
    public string $promoteOn = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    /** The enquiry this admission is made from ("Admit student" on Enquiries); admitting wins it. */
    public ?int $enquiryId = null;

    public function mount(): void
    {
        if ($family = request()->integer('family')) {
            $this->openCreate($family);
        } elseif ($enquiry = Enquiries::openFor(Auth::user()->shop, request()->query('enquiry'))) {
            // The parent who asked: their family if they're already one (a brother or sister here), else a new one from their name and phone.
            $this->openCreate($enquiry->customer_id);
            $this->enquiryId = $enquiry->id;

            if (! $enquiry->customer_id) {
                $this->familyName = $enquiry->name;
                $this->familyPhone = (string) $enquiry->phone;
            }

            $child = AdmissionForm::studentPrefill($enquiry);
            [$this->name, $this->gender, $this->dateOfBirth] = [$child['name'], $child['gender'], $child['date_of_birth']];
            $this->classSectionId = $child['class_section_id'] ?: $this->classSectionId;
        }
    }

    public function openCreate(?int $familyId = null): void
    {
        $this->reset(['editingId', 'name', 'gender', 'dateOfBirth', 'rollNo', 'concession', 'photo', 'feeOverrides', 'oneOffs', 'familyName', 'familyPhone', 'familySearch', 'familyId']);
        $this->relation = 'Father';
        $this->classSectionId = $this->section;
        $this->admittedOn = now('Asia/Karachi')->toDateString();
        $this->familyMode = $familyId ? 'existing' : 'new';
        $this->familyId = $familyId ? Customer::findOrFail($familyId)->id : null;
        $this->enquiryId = null;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'student-form');
    }

    public function openEdit(int $id): void
    {
        $student = $this->student($id);
        $this->editingId = $student->id;
        $this->name = $student->name;
        $this->gender = $student->gender?->value ?? '';
        $this->dateOfBirth = $student->date_of_birth?->toDateString() ?? '';
        $this->classSectionId = (string) $student->class_section_id;
        $this->rollNo = (string) $student->roll_no;
        $this->admittedOn = $student->admitted_on->toDateString();
        $this->concession = (float) $student->concession_percent > 0 ? rtrim(rtrim((string) $student->concession_percent, '0'), '.') : '';
        $this->relation = $student->guardian_relation ?? '';
        $this->photo = null;
        $this->oneOffs = [];
        $this->feeOverrides = $student->feeOverrides()->pluck('amount', 'fee_head_id')->map(fn ($a) => rtrim(rtrim((string) $a, '0'), '.'))->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'student-form');
    }

    public function save(): void
    {
        abort_unless(ClassScope::allows(Auth::user(), (int) $this->classSectionId ?: null), 403);

        $fields = [
            'name' => $this->name,
            'guardian_relation' => $this->relation ?: null,
            'gender' => $this->gender ?: null,
            'date_of_birth' => $this->dateOfBirth ?: null,
            'admitted_on' => $this->admittedOn,
            'class_section_id' => $this->classSectionId,
            'roll_no' => $this->rollNo,
            'concession_percent' => $this->concession === '' ? 0 : $this->concession,
            'photo' => $this->photo,
        ];

        try {
            if ($this->editingId) {
                Students::update($this->student($this->editingId), $fields, $this->feeOverrides);
                $message = 'Saved.';
            } else {
                $family = $this->familyMode === 'existing' ? ['customer_id' => $this->familyId] : ['name' => $this->familyName, 'phone' => $this->familyPhone];

                if ($this->familyMode === 'existing' && ! $this->familyId) {
                    throw ValidationException::withMessages(['familySearch' => 'Choose the family.']);
                }

                $admit = fn () => Students::admit(Auth::user()->shop_id, $fields, $family, $this->feeOverrides, $this->oneOffs, Auth::id());
                $enquiry = $this->enquiryId ? Enquiries::openFor(Auth::user()->shop, $this->enquiryId) : null;
                $student = $enquiry ? \App\Actions\Enquiries::convert($enquiry, \App\Enums\EnquiryOutcome::Student, $admit) : $admit();
                $message = $student->name.' admitted, no. '.$student->admission_no.'.'.($enquiry ? ' '.$enquiry->reference().' is won.' : '');
                $this->enquiryId = null;
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($this->fieldErrors($e->errors()));

            return;
        }

        $this->dispatch('close-modal', name: 'student-form');
        $this->toastSuccess($message);
    }

    public function chooseFamily(int $id): void
    {
        $this->familyId = Customer::findOrFail($id)->id;
        $this->familySearch = '';
    }

    public function openLeft(int $id): void
    {
        $this->leavingId = $this->student($id)->id;
        $this->leftOn = now('Asia/Karachi')->toDateString();
        $this->leftReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'student-left');
    }

    public function markLeft(): void
    {
        $this->validate(['leftOn' => ['required', 'date']]);
        Students::markLeft($this->student($this->leavingId), $this->leftOn, $this->leftReason);
        $this->dispatch('close-modal', name: 'student-left');
        $this->toastSuccess('Marked as left. No more vouchers or attendance for them.');
    }

    public function rejoin(int $id): void
    {
        try {
            Students::rejoin($this->student($id), now('Asia/Karachi')->toDateString());
            $this->toastSuccess('Back on the rolls.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function erase(int $id): void
    {
        try {
            Students::erase($this->student($id));
            $this->toastSuccess('Personal details erased. Their fee bills stay in your accounts.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openPromote(): void
    {
        $this->promoteFrom = $this->section;
        $this->promoteTo = '';
        $this->promoteOn = now('Asia/Karachi')->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'promote-form');
    }

    public function promote(): void
    {
        $this->validate(['promoteFrom' => ['required'], 'promoteTo' => ['required'], 'promoteOn' => ['required', 'date']]);
        abort_unless(ClassScope::allows(Auth::user(), (int) $this->promoteFrom) && ClassScope::allows(Auth::user(), (int) $this->promoteTo), 403);

        try {
            $count = Students::promote(Auth::user()->shop_id, (int) $this->promoteFrom, (int) $this->promoteTo, $this->promoteOn);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'promote-form');
        $this->toastSuccess($count.' '.str('student')->plural($count).' moved.');
    }

    /** The ID cards of the students listed (a class at a time; StudentCardPdfService caps a file). */
    public function idCards(\App\Services\StudentCardPdfService $cards): ?\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $students = $this->listed();

        if ($students->isEmpty()) {
            $this->toastError('No students to print.');

            return null;
        }

        return $cards->downloadMany($students, 'id-cards');
    }

    /** A student this user may open: in their classes, if they are limited to them. */
    protected function student(?int $id): Student
    {
        $student = Student::findOrFail($id);
        abort_unless(ClassScope::allows(Auth::user(), $student->class_section_id), 404);

        return $student;
    }

    /** @param  array<string, list<string>>  $errors  action field names to this form's */
    protected function fieldErrors(array $errors): array
    {
        $map = ['name' => 'name', 'date_of_birth' => 'dateOfBirth', 'admitted_on' => 'admittedOn', 'class_section_id' => 'classSectionId', 'roll_no' => 'rollNo', 'concession_percent' => 'concession', 'gender' => 'gender', 'guardian_relation' => 'relation'];

        return collect($errors)->mapWithKeys(fn ($messages, $key) => [$map[$key] ?? $key => $messages])->all();
    }

    /** @return \Illuminate\Support\Collection<int, Student> the students the filters list */
    protected function listed(): \Illuminate\Support\Collection
    {
        return ClassScope::apply(Student::query()->with(['section.schoolClass', 'family']), Auth::user())
            ->where('status', $this->status === 'left' ? StudentStatus::Left->value : StudentStatus::Active->value)
            ->when($this->section !== '', fn ($q) => $q->where('class_section_id', (int) $this->section))
            ->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$this->search.'%')->orWhere('admission_no', $this->search)->orWhere('roll_no', $this->search)
                ->orWhereHas('family', fn ($f) => $f->where('name', 'like', '%'.$this->search.'%')->orWhere('phone', 'like', '%'.$this->search.'%'))))
            ->orderBy('class_section_id')->orderByRaw('roll_no IS NULL, roll_no + 0, roll_no')->orderBy('name')
            ->limit(500)
            ->get();
    }

    public function with(): array
    {
        $user = Auth::user();
        $sections = ClassScope::apply(ClassSection::query()->with('schoolClass'), $user, 'id')->get()
            ->sortBy(fn (ClassSection $s) => sprintf('%05d-%s', $s->schoolClass?->sort_order ?? 0, $s->name))->values();
        $students = $this->listed();

        $heads = FeeHead::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        $classId = $sections->firstWhere('id', (int) $this->classSectionId)?->school_class_id;
        $phone = PhoneNumber::normalize($this->familyPhone);

        return [
            'sections' => $sections,
            'students' => $students,
            'heads' => $heads,
            'classAmounts' => $classId ? ClassFee::query()->where('school_class_id', $classId)->pluck('amount', 'fee_head_id') : collect(),
            'oneOffHeads' => $heads->filter(fn (FeeHead $h) => $h->frequency === FeeFrequency::OneOff),
            'familyMatches' => $this->familyMode === 'existing' && mb_strlen($this->familySearch) >= 2
                ? Customer::query()->where(fn ($q) => $q->where('name', 'like', '%'.$this->familySearch.'%')->orWhere('phone', 'like', '%'.$this->familySearch.'%'))->orderBy('name')->limit(8)->get()
                : collect(),
            'chosenFamily' => $this->familyId ? Customer::find($this->familyId) : null,
            'samePhoneFamily' => $this->familyMode === 'new' && $phone ? Customer::query()->where('phone_normalized', $phone)->orderBy('id')->first() : null,
            'limited' => ClassScope::limited($user),
            'canFees' => $user->hasAccessTo('fee-vouchers') || $user->hasAccessTo('fee-setup'),
            'classOptional' => $user->shop->usesTool(\App\Enums\EducationTool::Batches),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Who is studying, in which class, and their family">
            Students
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('classes.index') }}" wire:navigate>Classes</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        <x-ui.button variant="secondary" wire:click="idCards" data-id-cards>ID cards</x-ui.button>
        <x-ui.button variant="secondary" wire:click="openPromote">Promote</x-ui.button>
        <x-ui.button wire:click="openCreate" data-admit>Admit Student</x-ui.button>
    </div>


    <x-education.data-notice />

    @if ($limited && $sections->isEmpty())
        <x-ui.alert variant="warning" class="mb-4">No classes are assigned to you yet. Ask the owner to add you as a teacher of your class under Classes.</x-ui.alert>
    @endif

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="Class" for="filterSection" class="w-56">
            <x-ui.select wire:model.live="section" id="filterSection">
                <option value="">{{ $limited ? 'All my classes' : 'All classes' }}</option>
                @foreach ($sections as $s)
                    <option value="{{ $s->id }}">{{ $s->label() }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>
        <div class="inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="Status">
            @foreach (['active' => 'Studying', 'left' => 'Left'] as $value => $label)
                <button type="button" wire:click="$set('status', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $status === $value, 'text-ink-faint hover:text-ink' => $status !== $value])>{{ $label }}</button>
            @endforeach
        </div>
        <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Name, admission no., parent or phone" class="ml-auto w-72" aria-label="Search students" />
    </div>

    @if ($students->isEmpty())
        <x-ui.empty-state title="{{ $status === 'left' ? 'No one has left' : 'No students yet' }}" description="{{ $sections->isEmpty() ? 'Add your classes first, then admit students into them.' : 'Admit a student to add them, with their family.' }}" />
    @else
        <x-ui.table :headers="['Student', 'Class', 'Family', '']" data-students>
            @foreach ($students as $student)
                <tr wire:key="student-{{ $student->id }}">
                    <td class="px-4 py-2.5 text-sm">
                        <a href="{{ route('students.show', $student) }}" class="font-semibold text-ink hover:text-link hover:underline" wire:navigate>{{ $student->name }}</a>
                        <span class="block text-xs text-ink-faint">{{ $student->admission_no }}{{ $student->roll_no ? ' · roll '.$student->roll_no : '' }}{{ (float) $student->concession_percent > 0 ? ' · '.rtrim(rtrim((string) $student->concession_percent, '0'), '.').'% concession' : '' }}{{ $student->left_on ? ' · left '.$student->left_on->format('d M Y') : '' }}</span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $student->classLabel() }}</td>
                    <td class="px-4 py-2.5 text-sm">
                        <a href="{{ route('families.show', $student->customer_id) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $student->family?->name }}</a>
                        <span class="block text-xs text-ink-faint">{{ $student->guardian_relation ? $student->guardian_relation.' · ' : '' }}{{ $student->family?->phone }}</span>
                    </td>
                    <td class="px-4 py-2.5 text-right">
                        <div class="flex flex-wrap justify-end gap-1">
                            @if ($student->isActive())
                                <x-ui.button size="sm" variant="secondary" wire:click="openEdit({{ $student->id }})">Edit</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="openLeft({{ $student->id }})" data-left="{{ $student->id }}">Left</x-ui.button>
                            @elseif ($student->erased_at === null)
                                <x-ui.button size="sm" variant="secondary" wire:click="rejoin({{ $student->id }})">Rejoin</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="erase({{ $student->id }})" wire:confirm="Erase {{ $student->name }}'s personal details and attendance for good? Their fee bills stay in your accounts." data-erase="{{ $student->id }}">Erase details</x-ui.button>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="student-form" max-width="2xl">
        <form wire:submit="save" class="space-y-5 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit student' : 'Admit a student' }}</h2>
            @if ($enquiryId && ! $editingId)
                <p class="text-sm text-ink-muted" data-from-enquiry="{{ $enquiryId }}">From an admission enquiry: admitting the child marks the enquiry as won.</p>
            @endif

            @unless ($editingId)
                <fieldset class="space-y-3 rounded-xl border border-line p-4">
                    <legend class="px-1 text-sm font-semibold text-ink">Family</legend>
                    <div class="inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group">
                        @foreach (['new' => 'New family', 'existing' => 'Brother or sister already here'] as $value => $label)
                            <button type="button" wire:click="$set('familyMode', '{{ $value }}')" @class(['rounded-full px-3 py-1 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $familyMode === $value, 'text-ink-faint hover:text-ink' => $familyMode !== $value])>{{ $label }}</button>
                        @endforeach
                    </div>
                    @if ($familyMode === 'new')
                        <div class="grid gap-3 sm:grid-cols-3">
                            <x-ui.field label="Parent's name" name="familyName" for="familyName"><x-ui.input wire:model="familyName" id="familyName" /></x-ui.field>
                            <x-ui.field label="Mobile" name="familyPhone" for="familyPhone"><x-ui.input wire:model.live.debounce.400ms="familyPhone" id="familyPhone" inputmode="tel" placeholder="03xx xxxxxxx" /></x-ui.field>
                            <x-ui.field label="Relation" name="relation" for="relation">
                                <x-ui.select wire:model="relation" id="relation">
                                    @foreach (\App\Actions\Students::RELATIONS as $r)
                                        <option value="{{ $r }}">{{ $r }}</option>
                                    @endforeach
                                </x-ui.select>
                            </x-ui.field>
                        </div>
                        @if ($samePhoneFamily)
                            <p class="text-sm text-info" data-same-phone>This number is {{ $samePhoneFamily->name }}'s. The child joins that family.</p>
                        @endif
                    @else
                        @if ($chosenFamily)
                            <p class="text-sm text-ink" data-chosen-family><strong>{{ $chosenFamily->name }}</strong> · {{ $chosenFamily->phone }} <button type="button" wire:click="$set('familyId', null)" class="ml-2 text-xs font-semibold text-link hover:underline">Change</button></p>
                        @else
                            <x-ui.field label="Find the family" name="familySearch" for="familySearch"><x-ui.input wire:model.live.debounce.300ms="familySearch" id="familySearch" placeholder="Parent's name or mobile" /></x-ui.field>
                            @foreach ($familyMatches as $match)
                                <button type="button" wire:click="chooseFamily({{ $match->id }})" class="block w-full rounded-lg border border-line px-3 py-2 text-left text-sm hover:border-line-strong">{{ $match->name }} <span class="text-ink-faint">· {{ $match->phone }}</span></button>
                            @endforeach
                        @endif
                    @endif
                </fieldset>
            @endunless

            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Student's name" name="name" for="name"><x-ui.input wire:model="name" id="name" /></x-ui.field>
                <x-ui.field label="Class" name="classSectionId" for="classSectionId" :help="$classOptional ? 'Optional for a student in batches only' : null">
                    <x-ui.select wire:model.live="classSectionId" id="classSectionId">
                        <option value="">{{ $classOptional ? 'Batches only' : 'Choose…' }}</option>
                        @foreach ($sections as $s)
                            <option value="{{ $s->id }}">{{ $s->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Roll no." name="rollNo" for="rollNo" help="Optional"><x-ui.input wire:model="rollNo" id="rollNo" /></x-ui.field>
                <x-ui.field label="Admitted on" name="admittedOn" for="admittedOn"><x-ui.input wire:model="admittedOn" id="admittedOn" type="date" /></x-ui.field>
                <x-ui.field label="Boy / girl" name="gender" for="gender" help="Optional">
                    <x-ui.select wire:model="gender" id="gender">
                        <option value="">—</option>
                        @foreach (Gender::cases() as $g)
                            <option value="{{ $g->value }}">{{ $g->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Date of birth" name="dateOfBirth" for="dateOfBirth" help="Optional"><x-ui.input wire:model="dateOfBirth" id="dateOfBirth" type="date" /></x-ui.field>
                @if ($editingId)
                    <x-ui.field label="Relation of the parent" name="relation" for="relation">
                        <x-ui.select wire:model="relation" id="relation">
                            <option value="">—</option>
                            @foreach (\App\Actions\Students::RELATIONS as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
                <x-ui.field label="Photo" name="photo" for="photo" help="Optional. Kept private to your staff."><input type="file" wire:model="photo" id="photo" accept="image/*" class="block w-full text-sm text-ink-muted"></x-ui.field>
            </div>

            @if ($canFees && $heads->isNotEmpty())
                <fieldset class="space-y-3 rounded-xl border border-line p-4">
                    <legend class="px-1 text-sm font-semibold text-ink">Fees</legend>
                    <x-ui.field label="Concession %" name="concession" for="concession" help="Off fees that allow it, such as tuition (sibling, staff child, scholarship)" class="w-48"><x-ui.input wire:model="concession" id="concession" type="number" step="0.01" min="0" max="100" /></x-ui.field>
                    <details @if (array_filter($feeOverrides, fn ($v) => $v !== '')) open @endif>
                        <summary class="cursor-pointer text-sm font-semibold text-link">Own amounts for this student</summary>
                        <p class="mt-2 text-xs text-ink-faint">Leave blank for the class amount. 0 means not charged (for example no transport).</p>
                        <div class="mt-2 grid gap-2 sm:grid-cols-2">
                            @foreach ($heads as $head)
                                <x-ui.field :label="$head->name.($classAmounts->has($head->id) ? ' (class: Rs '.number_format((float) $classAmounts[$head->id], 0).')' : '')" name="feeOverrides.{{ $head->id }}" for="fee-{{ $head->id }}"><x-ui.input wire:model="feeOverrides.{{ $head->id }}" id="fee-{{ $head->id }}" type="number" step="0.01" min="0" /></x-ui.field>
                            @endforeach
                        </div>
                    </details>
                    @if (! $editingId && $oneOffHeads->isNotEmpty())
                        <div>
                            <p class="text-sm font-medium text-ink-muted">Put on the family's next voucher</p>
                            <div class="mt-1 flex flex-wrap gap-4">
                                @foreach ($oneOffHeads as $head)
                                    <x-ui.checkbox wire:model="oneOffs" value="{{ $head->id }}" :label="$head->name.($classAmounts->has($head->id) ? ' · Rs '.number_format((float) $classAmounts[$head->id], 0) : ' · no class amount')" />
                                @endforeach
                            </div>
                        </div>
                    @endif
                </fieldset>
            @endif

            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'student-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save,photo">{{ $editingId ? 'Save' : 'Admit' }}</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="student-left" max-width="sm">
        <form wire:submit="markLeft" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Student left</h2>
            <p class="text-sm text-ink-muted">No more vouchers or attendance from that day. What the family owes stays owed. Their photo is deleted.</p>
            <x-ui.field label="Left on" name="leftOn" for="leftOn"><x-ui.input wire:model="leftOn" id="leftOn" type="date" /></x-ui.field>
            <x-ui.field label="Reason" name="leftReason" for="leftReason" help="Optional"><x-ui.input wire:model="leftReason" id="leftReason" placeholder="Moved city, finished school…" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'student-left' })">Cancel</x-ui.button><x-ui.button type="submit">Mark as left</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="promote-form" max-width="md">
        <form wire:submit="promote" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Promote a class</h2>
            <p class="text-sm text-ink-muted">Everyone studying in one section moves to another, for example at the new session.</p>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="From" name="promoteFrom" for="promoteFrom">
                    <x-ui.select wire:model="promoteFrom" id="promoteFrom"><option value="">Choose…</option>@foreach ($sections as $s)<option value="{{ $s->id }}">{{ $s->label() }}</option>@endforeach</x-ui.select>
                </x-ui.field>
                <x-ui.field label="To" name="promoteTo" for="promoteTo">
                    <x-ui.select wire:model="promoteTo" id="promoteTo"><option value="">Choose…</option>@foreach ($sections as $s)<option value="{{ $s->id }}">{{ $s->label() }}</option>@endforeach</x-ui.select>
                </x-ui.field>
            </div>
            <x-ui.field label="From date" name="promoteOn" for="promoteOn"><x-ui.input wire:model="promoteOn" id="promoteOn" type="date" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'promote-form' })">Cancel</x-ui.button><x-ui.button type="submit">Move them</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
