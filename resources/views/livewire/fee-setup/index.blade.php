<?php

use App\Actions\FeeHeads;
use App\Enums\EducationTool;
use App\Enums\FeeFrequency;
use App\Enums\FeeShareBasis;
use App\Enums\FeeShareScope;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassFee;
use App\Models\FeeHead;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Fee Setup (Education group): the kinds of fee, what each costs per class,
 * the usual due day and the late fine. Changes apply to vouchers issued after
 * them; an unpaid voucher picks them up when reissued.
 *
 * Also the school's two teacher fee-share choices (App\Support\FeeShares):
 * whether a share is of the fee after concessions or the full fee, and
 * whether only batch fees count or class tuition too (a fee marked "counts
 * as tuition for teachers' fee share").
 *
 * A college with semesters also has fees charged "Each semester", flat or
 * per credit hour; a class in semesters is charged only those.
 */
new #[Layout('layouts.app')] #[Title('Fee Setup')] class extends Component
{
    use Toasts;

    public ?int $headId = null;
    public string $headName = '';
    public string $frequency = 'monthly';
    /** @var list<string> */
    public array $months = [];
    public bool $concessionApplies = false;
    public bool $perCreditHour = false;
    public bool $teacherShare = false;
    public bool $headActive = true;

    /** @var array<int, array<int, string>> class id => head id => amount */
    public array $amounts = [];

    public string $dueDay = '';
    public string $lateFine = '';

    public string $shareBasis = '';
    public string $shareScope = '';

    public function mount(): void
    {
        $shop = Auth::user()->shop;
        $this->dueDay = (string) $shop->fee_due_day;
        $this->lateFine = (float) $shop->fee_late_fine > 0 ? (string) (0 + $shop->fee_late_fine) : '';
        $this->shareBasis = ($shop->fee_share_basis ?? FeeShareBasis::AfterConcessions)->value;
        $this->shareScope = ($shop->fee_share_scope ?? FeeShareScope::Batches)->value;
        $this->loadAmounts();
    }

    protected function loadAmounts(): void
    {
        $this->amounts = [];

        foreach (ClassFee::query()->get() as $fee) {
            $this->amounts[$fee->school_class_id][$fee->fee_head_id] = (string) (0 + $fee->amount);
        }
    }

    public function openHead(?int $id = null): void
    {
        $head = $id ? FeeHead::findOrFail($id) : null;
        $this->headId = $head?->id;
        $this->headName = $head?->name ?? '';
        $this->frequency = $head?->frequency->value ?? FeeFrequency::Monthly->value;
        $this->months = array_map('strval', $head?->months ?? []);
        $this->concessionApplies = $head?->concession_applies ?? false;
        $this->perCreditHour = $head?->per_credit_hour ?? false;
        $this->teacherShare = $head?->teacher_share ?? false;
        $this->headActive = $head?->is_active ?? true;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'head-form');
    }

    public function saveHead(): void
    {
        try {
            FeeHeads::save(Auth::user()->shop_id, [
                'name' => $this->headName,
                'frequency' => $this->frequency,
                'months' => array_map('intval', $this->months),
                'concession_applies' => $this->concessionApplies,
                'per_credit_hour' => $this->perCreditHour,
                'teacher_share' => $this->teacherShare,
                'is_active' => $this->headActive,
            ], $this->headId ? FeeHead::findOrFail($this->headId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'name' ? 'headName' : $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'head-form');
        $this->toastSuccess('Saved.');
    }

    public function saveClass(int $classId): void
    {
        try {
            FeeHeads::setClassFees(SchoolClass::findOrFail($classId), $this->amounts[$classId] ?? []);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->loadAmounts();
        $this->toastSuccess('Fees saved for the class.');
    }

    public function saveSettings(): void
    {
        $this->validate(['dueDay' => ['required', 'integer', 'between:1,28'], 'lateFine' => ['nullable', 'numeric', 'min:0', 'max:100000']], [], ['dueDay' => 'due day', 'lateFine' => 'late fine']);
        Auth::user()->shop->update(['fee_due_day' => (int) $this->dueDay, 'fee_late_fine' => $this->lateFine === '' ? 0 : round((float) $this->lateFine, 2)]);
        $this->toastSuccess('Saved.');
    }

    public function saveShare(): void
    {
        $this->validate(['shareBasis' => ['required', Rule::enum(FeeShareBasis::class)], 'shareScope' => ['required', Rule::enum(FeeShareScope::class)]]);
        Auth::user()->shop->update(['fee_share_basis' => FeeShareBasis::from($this->shareBasis), 'fee_share_scope' => FeeShareScope::from($this->shareScope)]);
        $this->toastSuccess('Saved. It applies to payments from now on and to months not yet paid out.');
    }

    public function with(): array
    {
        return [
            'heads' => FeeHead::query()->orderBy('sort_order')->orderBy('id')->get(),
            'classes' => SchoolClass::query()->orderBy('sort_order')->orderBy('name')->get(),
            'semestersOn' => Auth::user()->shop->usesTool(EducationTool::Semesters),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('fee-vouchers.index') }}" back-label="Fee Vouchers" subtitle="Kinds of fee, what each class pays, due day and late fine">
            Fee Setup
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        <x-ui.button wire:click="openHead" data-add-head>Add Fee</x-ui.button>
    </div>


    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card :padding="false" class="lg:col-span-2">
            <h2 class="border-b border-line px-5 py-3 text-base font-bold text-ink">Kinds of fee</h2>
            <ul class="divide-y divide-line text-sm" data-fee-heads>
                @forelse ($heads as $head)
                    <li class="flex items-center justify-between gap-2 px-5 py-2.5" wire:key="head-{{ $head->id }}">
                        <span><span class="font-semibold {{ $head->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $head->name }}</span><span class="block text-xs text-ink-faint">{{ $head->whenLabel() }}{{ $head->concession_applies ? ' · concession applies' : '' }}{{ $head->teacher_share ? ' · counts for teacher share' : '' }}{{ $head->for_transport ? ' · transport routes' : '' }}</span></span>
                        <x-ui.button size="sm" variant="ghost" wire:click="openHead({{ $head->id }})">Edit</x-ui.button>
                    </li>
                @empty
                    <li class="px-5 py-6 text-ink-faint">No fees yet. Add Tuition fee first.</li>
                @endforelse
            </ul>
        </x-ui.card>

        <x-ui.card>
            <form wire:submit="saveSettings" class="space-y-3">
                <h2 class="text-base font-bold text-ink">Due date and late fine</h2>
                <x-ui.field label="Usually due on day" name="dueDay" for="dueDay" help="Of the voucher's month; you can change it when issuing."><x-ui.input wire:model="dueDay" id="dueDay" type="number" min="1" max="28" /></x-ui.field>
                <x-ui.field label="Late fine (Rs)" name="lateFine" for="lateFine" help="Once per voucher not paid by its due date, added to the family's next voucher. Blank for none."><x-ui.input wire:model="lateFine" id="lateFine" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.button type="submit" size="sm">Save</x-ui.button>
            </form>
        </x-ui.card>

        <div class="lg:col-span-2"><livewire:fee-setup.bank-challan /></div>

        <x-ui.card class="lg:col-start-3">
            <form wire:submit="saveShare" class="space-y-3" data-fee-share-settings>
                <h2 class="text-base font-bold text-ink">Teachers' fee share</h2>
                <p class="text-xs text-ink-faint">A teacher earns their % of what families pay, in the month they pay. Set each % on the batch, or per subject under Classes.</p>
                <x-ui.field label="A share of" name="shareBasis" for="shareBasis">
                    <x-ui.select wire:model="shareBasis" id="shareBasis">
                        @foreach (FeeShareBasis::cases() as $basis)
                            <option value="{{ $basis->value }}">{{ $basis->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Which fees" name="shareScope" for="shareScope">
                    <x-ui.select wire:model="shareScope" id="shareScope">
                        @foreach (FeeShareScope::cases() as $scope)
                            <option value="{{ $scope->value }}">{{ $scope->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.button type="submit" size="sm">Save</x-ui.button>
            </form>
        </x-ui.card>
    </div>

    <h2 class="mb-2 mt-6 text-base font-bold text-ink">What each class pays</h2>
    @if ($classes->isEmpty() || $heads->isEmpty())
        <x-ui.empty-state title="Add classes and fees first" description="Classes are under Students → Classes; kinds of fee are above." />
    @else
        <div class="space-y-3" data-class-fees>
            @foreach ($classes as $class)
                <x-ui.card wire:key="class-fees-{{ $class->id }}">
                    <form wire:submit="saveClass({{ $class->id }})" class="flex flex-wrap items-end gap-3">
                        <h3 class="w-full text-sm font-bold text-ink sm:w-40">{{ $class->name }}</h3>
                        @foreach ($heads->where('is_active', true)->filter(fn ($h) => ($h->frequency === FeeFrequency::PerSemester) === $class->inSemesters()) as $head)
                            <x-ui.field :label="$head->name.($head->per_credit_hour ? ' (per credit hr)' : '')" for="fee-{{ $class->id }}-{{ $head->id }}" class="w-36">
                                <x-ui.input wire:model="amounts.{{ $class->id }}.{{ $head->id }}" id="fee-{{ $class->id }}-{{ $head->id }}" type="number" min="0" step="1" placeholder="—" />
                            </x-ui.field>
                        @endforeach
                        <x-ui.button type="submit" size="sm" variant="secondary">Save</x-ui.button>
                    </form>
                </x-ui.card>
            @endforeach
        </div>
        <p class="mt-2 text-xs text-ink-faint">
            A class in semesters lists only its semester fees. Blank means the class isn't charged that fee.
            A student's own amount (under Students) beats the class amount.
        </p>
    @endif

    <x-ui.modal name="head-form" max-width="md">
        <form wire:submit="saveHead" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $headId ? 'Edit fee' : 'Add a fee' }}</h2>
            <x-ui.field label="Name" name="headName" for="headName"><x-ui.input wire:model="headName" id="headName" placeholder="Tuition fee, Transport, Lab…" /></x-ui.field>
            <x-ui.field label="Charged" name="frequency" for="frequency">
                <x-ui.select wire:model.live="frequency" id="frequency">
                    @foreach (FeeFrequency::cases() as $f)
                        @if ($f !== FeeFrequency::PerSemester || $semestersOn)
                            <option value="{{ $f->value }}">{{ $f->label() }}</option>
                        @endif
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if ($frequency === FeeFrequency::SetMonths->value)
                <div>
                    <p class="text-sm font-medium text-ink-muted">In these months</p>
                    <div class="mt-1 grid grid-cols-4 gap-2">
                        @foreach (\App\Models\FeeHead::MONTHS as $number => $name)
                            <x-ui.checkbox wire:model="months" value="{{ $number }}" :label="$name" />
                        @endforeach
                    </div>
                    <x-ui.error :messages="$errors->get('months')" />
                </div>
            @elseif ($frequency === FeeFrequency::PerSemester->value)
                <p class="text-sm text-ink-faint">On each semester's voucher, issued from the semester's Fees tab, for classes taught in semesters only.</p>
                <x-ui.checkbox wire:model="perCreditHour" value="1" label="Per credit hour: the class amount is the rate for each credit hour registered" />
            @elseif ($frequency === FeeFrequency::OneOff->value)
                <p class="text-sm text-ink-faint">Put on a voucher by ticking it when admitting a student, or as a charge on the family's page.</p>
            @endif
            <x-ui.checkbox wire:model="concessionApplies" value="1" label="A student's concession % comes off this fee" />
            <x-ui.checkbox wire:model="teacherShare" value="1" label="Counts as tuition for teachers' fee share" />
            @if ($headId)
                <x-ui.checkbox wire:model="headActive" value="1" label="In use" />
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'head-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
