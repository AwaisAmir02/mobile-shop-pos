<?php

use App\Actions\LibraryBooks;
use App\Actions\LibraryLoans;
use App\Enums\LibraryCopyStatus;
use App\Enums\LibraryLoanStatus;
use App\Enums\StudentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Models\Student;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\LibraryRules;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Library: Issue & Return (EducationTool::Library, App\Actions\LibraryLoans).
 * Issue a copy to a student (found by name or admission number; the copy by
 * its accession number or the book's title), take one back by its number
 * (any late fine waits on the family's next fee voucher), renew it, or mark
 * it lost. Below, every book out now, the late ones first.
 */
new #[Layout('layouts.app')] #[Title('Library')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(except: 'out')]
    public string $show = 'out';

    public string $studentSearch = '';
    public ?int $studentId = null;
    public string $bookSearch = '';
    public string $copyNumber = '';
    public string $dueOn = '';

    public string $backNumber = '';
    public ?int $loanId = null;
    public string $fine = '';
    public string $returnedOn = '';
    public string $lostCharge = '';

    public function boot(): void
    {
        BranchContext::current()->shopWideForRequest();
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function chooseStudent(int $id): void
    {
        $this->studentId = Student::where('status', StudentStatus::Active->value)->findOrFail($id)->id;
        $this->studentSearch = '';
    }

    public function chooseBook(int $bookId): void
    {
        $copy = LibraryBook::findOrFail($bookId)->availableCopies()->first();
        $this->copyNumber = $copy ? (string) $copy->accession_no : '';
        $this->bookSearch = '';

        if ($copy === null) {
            $this->toastError('No copy of that book is on the shelf.');
        }
    }

    public function issue(): void
    {
        $this->resetErrorBag();
        $shop = Auth::user()->shop;
        $copy = LibraryBooks::copyByNumber($shop->id, $this->copyNumber);

        if (! $this->studentId) {
            $this->addError('studentId', 'Choose the student.');

            return;
        }

        if ($copy === null) {
            $this->addError('copyNumber', 'No book has that number. Type the number in the book, or find it by title.');

            return;
        }

        try {
            $loan = LibraryLoans::issue($shop, $this->studentId, $copy, Auth::id(), $this->dueOn ?: null);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'copy' ? 'copyNumber' : $k => $m])->all());

            return;
        }

        $this->reset('studentId', 'copyNumber', 'dueOn');
        $this->toastSuccess($copy->book->title.' issued, due back '.$loan->due_on->format('D j M').'.');
    }

    /** Take back by the number in the book: opens its loan. */
    public function findReturn(): void
    {
        $this->resetErrorBag();
        $copy = LibraryBooks::copyByNumber(Auth::user()->shop_id, $this->backNumber);
        $loan = $copy ? LibraryLoan::where('library_copy_id', $copy->id)->where('status', LibraryLoanStatus::Issued->value)->latest('id')->first() : null;

        if ($loan === null) {
            $this->addError('backNumber', $copy ? $copy->reference().' isn\'t out on loan.' : 'No book has that number.');

            return;
        }

        $this->openReturn($loan->id);
    }

    public function openReturn(int $id): void
    {
        $loan = LibraryLoan::findOrFail($id);
        $this->loanId = $loan->id;
        $this->returnedOn = BatchExpiry::today();
        $this->fine = LibraryRules::rupees($this->fineDue($loan, $this->returnedOn));
        $this->lostCharge = LibraryRules::rupees((float) ($loan->book?->replacement_price ?? 0));
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'library-return');
    }

    public function updatedReturnedOn(): void
    {
        if ($this->loanId && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->returnedOn)) {
            $this->fine = LibraryRules::rupees($this->fineDue(LibraryLoan::findOrFail($this->loanId), $this->returnedOn));
        }
    }

    public function takeBack(): void
    {
        $this->loanAction(
            fn (LibraryLoan $loan) => LibraryLoans::takeBack($loan, Auth::id(), $this->returnedOn ?: null, $this->fine === '' ? null : (float) $this->fine),
            fn (LibraryLoan $loan) => (float) $loan->fine_amount > 0
                ? 'Back on the shelf. Fine of Rs '.LibraryRules::rupees((float) $loan->fine_amount).' goes on the next fee voucher.'
                : 'Back on the shelf.',
        );
    }

    public function renew(?int $id = null): void
    {
        $this->loanId = $id ?? $this->loanId;
        $this->loanAction(fn (LibraryLoan $loan) => LibraryLoans::renew($loan), fn (LibraryLoan $loan) => 'Renewed. Due back '.$loan->due_on->format('D j M').'.');
    }

    public function markLost(): void
    {
        $this->loanAction(fn (LibraryLoan $loan) => LibraryLoans::markLost($loan, Auth::id(), $this->lostCharge === '' ? 0.0 : (float) $this->lostCharge),
            fn (LibraryLoan $loan) => (float) $loan->lost_charge > 0 ? 'Marked lost. Rs '.LibraryRules::rupees((float) $loan->lost_charge).' goes on the next fee voucher.' : 'Marked lost.');
    }

    protected function loanAction(Closure $act, Closure $done): void
    {
        $this->resetErrorBag();

        try {
            $loan = $act(LibraryLoan::findOrFail((int) $this->loanId));
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'library-return');
        $this->reset('backNumber', 'loanId');
        $this->toastSuccess($done($loan));
    }

    protected function fineDue(LibraryLoan $loan, string $on): float
    {
        $shop = Auth::user()->shop;

        return LibraryLoans::chargesFines($shop) ? LibraryRules::for($shop)->fineFor(LibraryRules::lateDays($loan->due_on->toDateString(), $on)) : 0.0;
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $rules = LibraryRules::for($shop);
        $today = BatchExpiry::today();
        $term = trim($this->studentSearch);
        $bookTerm = trim($this->bookSearch);
        $out = LibraryLoan::query()->where('status', LibraryLoanStatus::Issued->value);
        $copy = $this->copyNumber !== '' ? LibraryBooks::copyByNumber($shop->id, $this->copyNumber) : null;

        return [
            'rules' => $rules,
            'fines' => LibraryLoans::chargesFines($shop),
            'today' => $today,
            'outCount' => (clone $out)->count(),
            'lateCount' => (clone $out)->where('due_on', '<', $today)->count(),
            'shelfCount' => LibraryCopy::query()->where('status', LibraryCopyStatus::Available->value)->count(),
            'loans' => (clone $out)->with(['book', 'copy', 'student.section.schoolClass'])
                ->when($this->show === 'late', fn ($q) => $q->where('due_on', '<', $today))->orderBy('due_on')->orderBy('id')->paginate(25),
            'student' => $this->studentId ? Student::with('section.schoolClass')->find($this->studentId) : null,
            'studentMatches' => $term === '' ? collect() : Student::query()->with('section.schoolClass')->where('status', StudentStatus::Active->value)
                ->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('admission_no', 'like', "%{$term}%"))->orderBy('name')->limit(8)->get(),
            'bookMatches' => $bookTerm === '' ? collect() : LibraryBook::query()->withCount('availableCopies')->where('is_active', true)
                ->where(fn ($q) => $q->where('title', 'like', "%{$bookTerm}%")->orWhere('author', 'like', "%{$bookTerm}%"))->orderBy('title')->limit(8)->get(),
            'copy' => $copy,
            'returning' => $this->loanId ? LibraryLoan::with(['book', 'copy', 'student'])->find($this->loanId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Lend books to students, take them back, and see who has what">Library</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="library" label="Library sections" />

    <x-ui.stat-row>
        <x-ui.stat label="Out now" :value="$outCount" />
        <x-ui.stat label="Late" :value="$lateCount" />
        <x-ui.stat label="On the shelf" :value="$shelfCount" />
        <x-ui.stat label="Late fine" :value="$fines ? 'Rs '.LibraryRules::rupees($rules->finePerDay).'/day' : 'Off'" :sub="$fines ? $rules->fineText() : 'Set it on Rules & Fines'" />
    </x-ui.stat-row>

    <div class="mb-6 grid gap-4 lg:grid-cols-2">
        <x-ui.card title="Issue a book" data-library-issue>
            <form wire:submit="issue" class="space-y-3">
                @if ($student)
                    <div class="flex items-center justify-between rounded-lg bg-surface-sunken px-3 py-2 text-sm" data-issue-student="{{ $student->id }}">
                        <span><span class="font-semibold text-ink">{{ $student->name }}</span> <span class="text-ink-faint">· {{ $student->admission_no }} · {{ $student->classLabel() }}</span></span>
                        <button type="button" wire:click="$set('studentId', null)" class="text-xs text-link">Change</button>
                    </div>
                @else
                    <x-ui.field label="Student" name="studentId" for="libStudent">
                        <x-ui.input wire:model.live.debounce.300ms="studentSearch" id="libStudent" placeholder="Name or admission no." autocomplete="off" />
                    </x-ui.field>
                    @if ($studentMatches->isNotEmpty())
                        <ul class="divide-y divide-line rounded-lg border border-line text-sm" data-student-matches>
                            @foreach ($studentMatches as $match)
                                <li><button type="button" wire:click="chooseStudent({{ $match->id }})"
                                    class="block w-full px-3 py-2 text-left hover:bg-surface-sunken">{{ $match->name }} <span
                                    class="text-ink-faint">· {{ $match->admission_no }} · {{ $match->classLabel() }}</span></button></li>
                            @endforeach
                        </ul>
                    @endif
                @endif
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Book number" name="copyNumber" for="libCopy" help="The accession number in the book">
                        <x-ui.input wire:model.live.debounce.400ms="copyNumber" id="libCopy" inputmode="numeric" autocomplete="off" />
                    </x-ui.field>
                    <x-ui.field label="Due back" name="dueOn" for="libDue" :help="'Leave empty for '.$rules->loanDays.' days'"><x-ui.input wire:model="dueOn" id="libDue" type="date" /></x-ui.field>
                </div>
                @if ($copy)
                    @php($onShelf = $copy->status === LibraryCopyStatus::Available)
                    <p class="text-sm text-ink-muted" data-issue-copy>{{ $copy->reference() }}: {{ $copy->book?->label() }} · <span
                        @class(['text-success' => $onShelf, 'text-danger' => ! $onShelf])>{{ $copy->status->label() }}</span></p>
                @endif
                <x-ui.field label="Or find the book" for="libBook"><x-ui.input wire:model.live.debounce.300ms="bookSearch" id="libBook" placeholder="Title or author" autocomplete="off" /></x-ui.field>
                @if ($bookMatches->isNotEmpty())
                    <ul class="divide-y divide-line rounded-lg border border-line text-sm" data-book-matches>
                        @foreach ($bookMatches as $book)
                            <li><button type="button" wire:click="chooseBook({{ $book->id }})"
                                class="block w-full px-3 py-2 text-left hover:bg-surface-sunken" @disabled($book->available_copies_count === 0)>{{ $book->label() }} <span
                                class="text-ink-faint">· {{ $book->available_copies_count }} on the shelf</span></button></li>
                        @endforeach
                    </ul>
                @endif
                <div class="flex justify-end"><x-ui.button type="submit" data-issue-book>Issue</x-ui.button></div>
            </form>
        </x-ui.card>

        <x-ui.card title="Take a book back" data-library-return>
            <form wire:submit="findReturn" class="space-y-3">
                <x-ui.field label="Book number" name="backNumber" for="libBack" help="The accession number in the book">
                    <x-ui.input wire:model="backNumber" id="libBack" inputmode="numeric" autocomplete="off" />
                </x-ui.field>
                <div class="flex justify-end"><x-ui.button type="submit" variant="secondary" data-find-return>Find</x-ui.button></div>
            </form>
            <p class="mt-3 text-xs text-ink-faint">
                {{ $fines ? $rules->fineText().' Fines go on the family\'s next fee voucher.' : 'No late fine is charged. The owner sets fines on Rules & Fines.' }}
            </p>
        </x-ui.card>
    </div>

    <div class="mb-3 flex items-center justify-between gap-3">
        <h2 class="text-base font-bold text-ink">Books out</h2>
        <x-ui.segmented name="show" wire:model.live="show" :options="['out' => 'All out', 'late' => 'Late ('.$lateCount.')']" label="Show" class="max-w-xs" />
    </div>
    @if ($loans->isEmpty())
        <x-ui.empty-state :title="$show === 'late' ? 'Nothing is late' : 'No books out'" description="Books issued to students show here until they come back." />
    @else
        <x-ui.table :headers="['Book', 'Student', 'Due back', '']" data-library-loans>
            @foreach ($loans as $loan)
                @php($late = LibraryRules::lateDays($loan->due_on->toDateString(), $today))
                <tr wire:key="loan-{{ $loan->id }}" data-loan="{{ $loan->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $loan->book?->title }}<span class="block text-xs text-ink-faint">{{ $loan->copy?->reference() }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink"><a href="{{ route('students.show', $loan->student_id) }}" wire:navigate
                        class="hover:underline">{{ $loan->student?->name }}</a><span class="block text-xs text-ink-faint">{{ $loan->student?->classLabel() }}</span></td>
                    <td class="px-4 py-2.5 text-sm">
                        <span @class(['font-semibold text-danger' => $late > 0, 'text-ink-muted' => $late === 0])>{{ $loan->due_on->format('D j M') }}</span>
                        @if ($late > 0)
                            @php($soFar = $fines && $rules->fineFor($late) > 0 ? ' · Rs '.LibraryRules::rupees($rules->fineFor($late)).' so far' : '')
                            <span class="block text-xs text-danger" data-late-days>{{ $late }} {{ str('day')->plural($late) }} late{{ $soFar }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        <x-ui.button size="sm" variant="ghost" wire:click="renew({{ $loan->id }})" data-renew="{{ $loan->id }}">Renew</x-ui.button>
                        <x-ui.button size="sm" variant="secondary" wire:click="openReturn({{ $loan->id }})" data-take-back="{{ $loan->id }}">Take back</x-ui.button>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $loans->links() }}</div>
    @endif

    <x-ui.modal name="library-return" max-width="md">
        @if ($returning)
            <div class="space-y-4 p-6" data-return-form>
                <h2 class="text-lg font-bold text-ink">{{ $returning->book?->title }}</h2>
                <p class="text-sm text-ink-muted">
                    {{ $returning->copy?->reference() }} · {{ $returning->student?->name }} · issued {{ $returning->issued_on->format('j M') }},
                    due {{ $returning->due_on->format('j M Y') }}{{ $returning->renewals ? ' · renewed '.$returning->renewals.'x' : '' }}
                </p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Came back on" name="returnedOn" for="libReturnedOn"><x-ui.input wire:model.live="returnedOn" id="libReturnedOn" type="date" :max="$today" /></x-ui.field>
                    <x-ui.field label="Late fine (Rs)" name="fine" for="libFine" :help="$fines ? 'Lower it, or 0 to let it go' : 'Fines are off'">
                        <x-ui.input wire:model="fine" id="libFine" type="number" min="0" step="1" :disabled="! $fines" />
                    </x-ui.field>
                </div>
                <x-ui.error :messages="$errors->get('loan')" />
                <div class="flex flex-wrap justify-end gap-2">
                    <x-ui.button variant="ghost" wire:click="renew" data-renew-loan>Renew instead</x-ui.button>
                    <x-ui.button wire:click="takeBack" data-confirm-return>Take back</x-ui.button>
                </div>
                <details class="rounded-lg border border-line px-3 py-2 text-sm" data-lost>
                    <summary class="cursor-pointer font-semibold text-danger">It is lost</summary>
                    <div class="mt-2 flex flex-wrap items-end gap-3">
                        <x-ui.field label="Charge the family (Rs)" name="lostCharge" for="libLost" help="On the next fee voucher; 0 for nothing">
                            <x-ui.input wire:model="lostCharge" id="libLost" type="number" min="0" step="1" />
                        </x-ui.field>
                        <x-ui.button variant="danger-outline" wire:click="markLost" confirm="Mark this copy lost?" data-mark-lost>Mark lost</x-ui.button>
                    </div>
                </details>
            </div>
        @endif
    </x-ui.modal>
</div>
