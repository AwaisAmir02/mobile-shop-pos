<?php

use App\Actions\LibraryBooks;
use App\Enums\LibraryCopyStatus;
use App\Enums\LibraryLoanStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Library: Books (App\Actions\LibraryBooks): the catalogue, each title with
 * its copies and their accession numbers. A title is deleted only while it
 * has never been lent; otherwise it is put away. A copy is withdrawn, never
 * deleted, so its loans stay.
 */
new #[Layout('layouts.app')] #[Title('Library Books')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: false)]
    public bool $putAway = false;

    public ?int $editingId = null;
    public string $title = '';
    public string $author = '';
    public string $isbn = '';
    public string $publisher = '';
    public string $category = '';
    public string $shelf = '';
    public string $replacementPrice = '';
    public string $copies = '1';

    public ?int $viewingId = null;
    public string $moreCopies = '1';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openForm(?int $id = null): void
    {
        $book = $id ? LibraryBook::findOrFail($id) : null;
        $this->editingId = $book?->id;
        $this->title = (string) $book?->title;
        $this->author = (string) $book?->author;
        $this->isbn = (string) $book?->isbn;
        $this->publisher = (string) $book?->publisher;
        $this->category = (string) $book?->category;
        $this->shelf = (string) $book?->shelf;
        $this->replacementPrice = $book?->replacement_price !== null ? rtrim(rtrim((string) $book->replacement_price, '0'), '.') : '';
        $this->copies = $book ? '0' : '1';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'book-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();

        try {
            $book = LibraryBooks::save($this->editingId ? LibraryBook::findOrFail($this->editingId) : null, Auth::user()->shop, [
                'title' => $this->title, 'author' => $this->author, 'isbn' => $this->isbn, 'publisher' => $this->publisher,
                'category' => $this->category, 'shelf' => $this->shelf, 'replacement_price' => $this->replacementPrice,
            ], $this->editingId ? 0 : (int) $this->copies);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'replacement_price' ? 'replacementPrice' : $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'book-form');
        $this->toastSuccess($this->editingId ? 'Saved.' : $book->title.' added. Write each copy\'s number in it: '.$this->numbers($book).'.');
    }

    public function openCopies(int $id): void
    {
        $this->viewingId = LibraryBook::findOrFail($id)->id;
        $this->moreCopies = '1';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'book-copies');
    }

    public function addCopies(): void
    {
        try {
            $made = LibraryBooks::addCopies(LibraryBook::findOrFail((int) $this->viewingId), (int) $this->moreCopies);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess(count($made).' '.str('copy')->plural(count($made)).' added: '.collect($made)->map->reference()->implode(', ').'.');
    }

    public function withdraw(int $copyId): void
    {
        $this->attempt(fn () => LibraryBooks::withdraw(LibraryCopy::findOrFail($copyId), null), 'Withdrawn. Its loans are kept.');
    }

    public function restore(int $copyId): void
    {
        $this->attempt(fn () => LibraryBooks::restore(LibraryCopy::findOrFail($copyId)), 'Back on the shelf.');
    }

    public function remove(int $id): void
    {
        $this->attempt(fn () => LibraryBooks::remove(LibraryBook::findOrFail($id)) ? 'Deleted.' : 'Put away: it has been lent before, so its history stays.', null);
    }

    public function bringBack(int $id): void
    {
        LibraryBook::findOrFail($id)->update(['is_active' => true]);
        $this->toastSuccess('Back in the catalogue.');
    }

    protected function attempt(Closure $action, ?string $done): void
    {
        try {
            $result = $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($done ?? (string) $result);
    }

    protected function numbers(LibraryBook $book): string
    {
        return $book->copies()->get()->map->reference()->implode(', ') ?: 'no copies yet';
    }

    public function with(): array
    {
        $term = trim($this->search);

        return [
            'books' => LibraryBook::query()->withCount(['stockCopies', 'availableCopies'])
                ->where('is_active', ! $this->putAway)
                ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', "%{$term}%")->orWhere('author', 'like', "%{$term}%")
                    ->orWhere('isbn', 'like', "%{$term}%")->orWhere('category', 'like', "%{$term}%")))
                ->orderBy('title')->paginate(30),
            'viewing' => $this->viewingId ? LibraryBook::with('copies')->find($this->viewingId) : null,
            'borrowers' => $this->viewingId ? LibraryLoan::with('student')->where('library_book_id', $this->viewingId)
                ->where('status', LibraryLoanStatus::Issued->value)->get()->keyBy('library_copy_id') : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Every book in the library, and its numbered copies">Library</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="library" label="Library sections" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3" data-page-actions>
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Title, author, ISBN or category" aria-label="Search books" class="w-64" />
            <label class="flex items-center gap-2 text-sm text-ink-muted"><input type="checkbox" wire:model.live="putAway"
                class="rounded border-line-strong text-link focus:ring-link"> Put away</label>
        </div>
        <x-ui.button wire:click="openForm" data-new-book>Add Book</x-ui.button>
    </div>

    @if ($books->isEmpty())
        <x-ui.empty-state :title="$search !== '' ? 'No book matches' : 'No books yet'" description="Add each title with how many copies you have. Every copy gets a number to write inside it." />
    @else
        <x-ui.table :headers="['Book', 'Category / shelf', 'Copies', '']" data-library-books>
            @foreach ($books as $book)
                <tr wire:key="book-{{ $book->id }}" data-book="{{ $book->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink"><span class="font-semibold">{{ $book->title }}</span><span
                        class="block text-xs text-ink-faint">{{ collect([$book->author, $book->publisher, $book->isbn])->filter()->implode(' · ') ?: '—' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $book->category ?: '—' }}{{ $book->shelf ? ' · shelf '.$book->shelf : '' }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink" data-copies="{{ $book->stock_copies_count }}">{{ $book->available_copies_count }} of {{ $book->stock_copies_count }} on the shelf</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        <x-ui.button size="sm" variant="secondary" wire:click="openCopies({{ $book->id }})" data-open-copies="{{ $book->id }}">Copies</x-ui.button>
                        <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $book->id }})">Edit</x-ui.button>
                        @if ($book->is_active)
                            <x-ui.button size="sm" variant="ghost" wire:click="remove({{ $book->id }})"
                                confirm="Remove {{ $book->title }}? If it has been lent before it is put away instead, with its history.">Remove</x-ui.button>
                        @else
                            <x-ui.button size="sm" variant="ghost" wire:click="bringBack({{ $book->id }})">Bring back</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $books->links() }}</div>
    @endif

    <x-ui.modal name="book-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-book-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit book' : 'Add a book' }}</h2>
            <x-ui.field label="Title" name="title" for="bookTitle"><x-ui.input wire:model="title" id="bookTitle" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Author" name="author" for="bookAuthor" help="Optional"><x-ui.input wire:model="author" id="bookAuthor" /></x-ui.field>
                <x-ui.field label="Publisher" name="publisher" for="bookPublisher" help="Optional"><x-ui.input wire:model="publisher" id="bookPublisher" /></x-ui.field>
                <x-ui.field label="ISBN" name="isbn" for="bookIsbn" help="Optional"><x-ui.input wire:model="isbn" id="bookIsbn" /></x-ui.field>
                <x-ui.field label="Category" name="category" for="bookCategory" help="Optional: Fiction, Science, Urdu"><x-ui.input wire:model="category" id="bookCategory" /></x-ui.field>
                <x-ui.field label="Shelf" name="shelf" for="bookShelf" help="Optional: where it sits"><x-ui.input wire:model="shelf" id="bookShelf" /></x-ui.field>
                <x-ui.field label="Price if lost (Rs)" name="replacementPrice" for="bookPrice" help="Optional: what a family is charged for a lost copy">
                    <x-ui.input wire:model="replacementPrice" id="bookPrice" type="number" min="0" step="1" />
                </x-ui.field>
            </div>
            @unless ($editingId)
                <x-ui.field label="Copies" name="copies" for="bookCopies" help="How many you have; each gets its own number">
                    <x-ui.input wire:model="copies" id="bookCopies" type="number" min="0" max="100" class="w-28" />
                </x-ui.field>
            @endunless
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary"
                x-on:click="$dispatch('close-modal', { name: 'book-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="book-copies" max-width="lg">
        @if ($viewing)
            <div class="space-y-4 p-6" data-book-copies>
                <h2 class="text-lg font-bold text-ink">{{ $viewing->title }}</h2>
                <ul class="max-h-72 divide-y divide-line overflow-y-auto rounded-lg border border-line text-sm">
                    @forelse ($viewing->copies as $copy)
                        <li wire:key="copy-{{ $copy->id }}" class="flex items-center justify-between gap-2 px-3 py-2" data-copy="{{ $copy->accession_no }}">
                            @php($borrow = $borrowers->get($copy->id))
                            <span><span class="font-semibold text-ink">{{ $copy->reference() }}</span>
                                <span class="text-ink-faint">· {{ $copy->status->label() }}{{ $borrow ? ': '.$borrow->student?->name.', due '.$borrow->due_on->format('j M') : '' }}</span></span>
                            @if ($copy->status === LibraryCopyStatus::Available)
                                <x-ui.button size="sm" variant="ghost" wire:click="withdraw({{ $copy->id }})" confirm="Withdraw {{ $copy->reference() }} (worn out, given away)?">Withdraw</x-ui.button>
                            @elseif (! $copy->status->inStock())
                                <x-ui.button size="sm" variant="ghost" wire:click="restore({{ $copy->id }})">Back on the shelf</x-ui.button>
                            @endif
                        </li>
                    @empty
                        <li class="px-3 py-2 text-ink-faint">No copies yet.</li>
                    @endforelse
                </ul>
                <form wire:submit="addCopies" class="flex flex-wrap items-end gap-3">
                    <x-ui.field label="Add copies" name="copies" for="moreCopies"><x-ui.input wire:model="moreCopies" id="moreCopies" type="number" min="1" max="100" class="w-24" /></x-ui.field>
                    <x-ui.button type="submit" variant="secondary" data-add-copies>Add</x-ui.button>
                </form>
            </div>
        @endif
    </x-ui.modal>
</div>
