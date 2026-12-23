<?php

use App\Enums\EducationTool;
use App\Livewire\Concerns\Toasts;
use App\Support\LibraryRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Library: Rules & Fines (App\Support\LibraryRules), the owner's settings:
 * how long a book goes out, how many a student may have, renewals, and
 * whether a late fine applies, after how many free days, how much a day and
 * at most how much a book. Fines go on the family's next fee voucher.
 */
new #[Layout('layouts.app')] #[Title('Library Rules')] class extends Component
{
    use Toasts;

    public string $loanDays = '14';
    public string $maxBooks = '2';
    public string $maxRenewals = '1';
    public bool $finesEnabled = false;
    public string $graceDays = '0';
    public string $finePerDay = '';
    public string $fineCap = '';

    public function mount(): void
    {
        $rules = LibraryRules::for(Auth::user()->shop);
        $this->loanDays = (string) $rules->loanDays;
        $this->maxBooks = (string) $rules->maxBooks;
        $this->maxRenewals = (string) $rules->maxRenewals;
        $this->finesEnabled = $rules->finesEnabled;
        $this->graceDays = (string) $rules->graceDays;
        $this->finePerDay = $rules->finePerDay > 0 ? LibraryRules::rupees($rules->finePerDay) : '';
        $this->fineCap = $rules->fineCap !== null ? LibraryRules::rupees($rules->fineCap) : '';
    }

    public function save(): void
    {
        $this->resetErrorBag();

        try {
            $rules = LibraryRules::save(Auth::user()->shop, [
                'loan_days' => $this->loanDays, 'max_books' => $this->maxBooks, 'max_renewals' => $this->maxRenewals, 'fines_enabled' => $this->finesEnabled,
                'grace_days' => $this->graceDays, 'fine_per_day' => $this->finePerDay, 'fine_cap' => $this->fineCap,
            ]);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [str($k)->camel()->toString() => $m])->all());

            return;
        }

        $this->toastSuccess('Saved. '.$rules->fineText());
    }

    public function with(): array
    {
        $rules = new LibraryRules((int) $this->loanDays, (int) $this->maxBooks, (int) $this->maxRenewals, $this->finesEnabled, (int) $this->graceDays,
            (float) ($this->finePerDay === '' ? 0 : $this->finePerDay), (float) $this->fineCap > 0 ? (float) $this->fineCap : null);

        return [
            'hasVouchers' => Auth::user()->shop->usesTool(EducationTool::Fees),
            'example' => collect([3, 7, 15])->mapWithKeys(fn (int $late) => [$late => $rules->fineFor($late)]),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="How long books go out, and the late fine">Library</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="library" label="Library sections" />

    <form wire:submit="save" class="space-y-6" data-library-rules>
        <x-ui.card title="Lending">
            <div class="grid gap-4 sm:grid-cols-3">
                <x-ui.field label="A book goes out for (days)" name="loanDays" for="loanDays"><x-ui.input wire:model="loanDays" id="loanDays" type="number" min="1" max="180" /></x-ui.field>
                <x-ui.field label="Books a student may have" name="maxBooks" for="maxBooks" help="0 for no limit"><x-ui.input
                    wire:model="maxBooks" id="maxBooks" type="number" min="0" max="20" /></x-ui.field>
                <x-ui.field label="Renewals per loan" name="maxRenewals" for="maxRenewals" help="0 for none"><x-ui.input
                    wire:model="maxRenewals" id="maxRenewals" type="number" min="0" max="10" /></x-ui.field>
            </div>
        </x-ui.card>

        <x-ui.card title="Late fine">
            @unless ($hasVouchers)
                <x-ui.alert variant="warning" class="mb-4">Late fines go on fee vouchers, and your plan has no fee vouchers, so no fine can be charged.</x-ui.alert>
            @endunless
            <x-ui.checkbox wire:model.live="finesEnabled" label="Charge a fine when a book comes back late" />
            <x-ui.error :messages="$errors->get('finesEnabled')" />
            @if ($finesEnabled)
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <x-ui.field label="Free days after the due date" name="graceDays" for="graceDays" help="No fine for these days">
                        <x-ui.input wire:model.live.debounce.400ms="graceDays" id="graceDays" type="number" min="0" max="60" />
                    </x-ui.field>
                    <x-ui.field label="Fine per day late (Rs)" name="finePerDay" for="finePerDay" help="For each day after the free days">
                        <x-ui.input wire:model.live.debounce.400ms="finePerDay" id="finePerDay" type="number" min="0" step="1" />
                    </x-ui.field>
                    <x-ui.field label="Most fine for one book (Rs)" name="fineCap" for="fineCap" help="Optional">
                        <x-ui.input wire:model.live.debounce.400ms="fineCap" id="fineCap" type="number" min="0" step="1" />
                    </x-ui.field>
                </div>
                <p class="mt-3 text-sm text-ink-muted" data-fine-example>
                    @foreach ($example as $late => $amount)
                        {{ $late }} days late: Rs {{ LibraryRules::rupees($amount) }}{{ $loop->last ? '.' : ' · ' }}
                    @endforeach
                </p>
                <p class="mt-1 text-xs text-ink-faint">The fine is fixed when the book comes back, and goes on the family's next fee voucher. The librarian can lower it or let it go then.</p>
            @endif
        </x-ui.card>

        <div class="flex justify-end"><x-ui.button type="submit" data-save-rules>Save</x-ui.button></div>
    </form>
</div>
