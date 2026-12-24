<?php

use App\Actions\FeeVouchers;
use App\Actions\SemesterFees;
use App\Enums\AcademicMode;
use App\Enums\EducationTool;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\FeeVoucher;
use App\Models\Semester;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * A semester's fee vouchers: issue them for every class in semesters or one
 * section, from the fee heads charged "Each semester" (SemesterFees), and see
 * those issued. They are ordinary fee vouchers, collected and chased like
 * monthly ones under Fee Vouchers.
 */
new class extends Component
{
    use Toasts;

    public Semester $semester;

    public string $sectionId = '';
    public string $issuedOn = '';
    public string $dueOn = '';

    public function mount(Semester $semester): void
    {
        abort_unless(Auth::user()->shop->usesTool(EducationTool::Fees) && Auth::user()->hasAccessTo('fee-vouchers'), 403);
        $this->semester = $semester;
        $this->issuedOn = now('Asia/Karachi')->toDateString();
        $this->dueOn = FeeVouchers::defaultDueOn(Auth::user()->shop, SemesterFees::month($semester)->format('Y-m'), $this->issuedOn);
    }

    /** @return list<int>|null */
    protected function sectionIds(): ?array
    {
        return $this->sectionId === '' ? null : [(int) $this->sectionId];
    }

    public function issue(): void
    {
        abort_unless(Auth::user()->hasAccessTo('fee-vouchers'), 403);

        try {
            $result = SemesterFees::generate($this->semester, $this->sectionIds(), $this->issuedOn, $this->dueOn, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->resetErrorBag();
        $this->toastSuccess($result['issued'] > 0
            ? $result['issued'].' voucher(s) issued, Rs '.number_format($result['total']).' in all.'
            : 'Nothing new to bill: everyone registered is already billed for this semester.');
    }

    public function with(): array
    {
        $preview = SemesterFees::preview($this->semester, $this->sectionIds(), $this->issuedOn ?: now('Asia/Karachi')->toDateString());
        $vouchers = FeeVoucher::query()->with(['family', 'sale'])->where('semester_id', $this->semester->id)->latest('id')->limit(100)->get();

        return [
            'sections' => ClassSection::query()->with('schoolClass')
                ->whereHas('schoolClass', fn ($q) => $q->where('academic_mode', AcademicMode::Semester->value))
                ->get()->sortBy(fn (ClassSection $s) => $s->label())->values(),
            'heads' => SemesterFees::heads(Auth::user()->shop_id),
            'previewCount' => $preview->count(),
            'previewTotal' => round((float) $preview->sum('total'), 2),
            'vouchers' => $vouchers->reject->isCancelled()->values(),
        ];
    }
}; ?>

<div data-semester-fees>
    @if ($heads->isEmpty())
        <x-ui.alert variant="warning" class="mb-4">
            No fee is charged "Each semester" yet. Add one under <a href="{{ route('fee-setup.index') }}" class="font-semibold underline" wire:navigate>Fee Setup</a>
            (tuition per credit hour, a semester registration fee…) and set its amount for each programme.
        </x-ui.alert>
    @endif

    <x-ui.card class="mb-4">
        <form wire:submit="issue" class="grid grid-cols-1 items-end gap-3 sm:grid-cols-4">
            <div wire:key="fees-section-{{ $semester->id }}-{{ $sectionId }}">
                <x-ui.field label="For" for="fees-section">
                    <x-ui.select wire:model.live="sectionId" id="fees-section">
                        <option value="">Every class in semesters</option>
                        @foreach ($sections as $option)
                            <option value="{{ $option->id }}">{{ $option->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
            <x-ui.field label="Issue date" name="issuedOn" for="fees-issued"><x-ui.input wire:model.live="issuedOn" id="fees-issued" type="date" /></x-ui.field>
            <x-ui.field label="Due date" name="dueOn" for="fees-due"><x-ui.input wire:model="dueOn" id="fees-due" type="date" /></x-ui.field>
            <x-ui.button type="submit" :disabled="$previewCount === 0" data-issue-semester>Issue vouchers</x-ui.button>
        </form>
        <p class="mt-3 text-sm text-ink-muted" data-fees-preview>
            @if ($previewCount > 0)
                {{ $previewCount }} famil{{ $previewCount === 1 ? 'y' : 'ies' }} to bill, Rs {{ number_format($previewTotal) }} in all.
            @else
                Nothing to bill: no one registered is unbilled for this semester.
            @endif
        </p>
        <p class="mt-1 text-xs text-ink-faint">Only students registered for courses are billed, each fee once per semester. Students of classes in semesters never get monthly fees.</p>
    </x-ui.card>

    @if ($vouchers->isNotEmpty())
        <x-ui.table :headers="['Voucher', 'Family', 'Total', 'Status']" data-semester-vouchers>
            @foreach ($vouchers as $voucher)
                <tr wire:key="sv-{{ $voucher->id }}">
                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('fee-vouchers.show', $voucher) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $voucher->number() }}</a></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $voucher->family?->name }}</td>
                    <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($voucher->total()) }}</td>
                    <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$voucher->statusVariant()">{{ $voucher->statusLabel() }}</x-ui.badge></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</div>
