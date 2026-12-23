<?php

namespace App\Actions;

use App\Enums\LibraryCopyStatus;
use App\Models\LibraryBook;
use App\Models\LibraryCopy;
use App\Models\LibraryLoan;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The school library's catalogue (EducationTool::Library): each title and
 * its copies. Every copy gets the next accession number of the shop's own
 * running count, the number written or stuck in the book, so the librarian
 * finds a copy by it when issuing or taking it back.
 *
 * A copy is never deleted once it has been lent (its loans are the history);
 * it is withdrawn instead. A title is deleted only while none of its copies
 * has ever been lent, otherwise it is put away (is_active off).
 */
class LibraryBooks
{
    public const MAX_COPIES_AT_ONCE = 100;

    /**
     * @param  array{title: mixed, author: mixed, isbn: mixed, publisher: mixed, category: mixed, shelf: mixed, replacement_price: mixed}  $fields
     */
    public static function save(?LibraryBook $book, Shop $shop, array $fields, int $copies = 0): LibraryBook
    {
        $fields = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $fields);
        $data = validator($fields + ['copies' => $copies], [
            'title' => ['required', 'string', 'max:200'],
            'author' => ['nullable', 'string', 'max:150'],
            'isbn' => ['nullable', 'string', 'max:20'],
            'publisher' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', 'max:60'],
            'shelf' => ['nullable', 'string', 'max:40'],
            'replacement_price' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'copies' => ['integer', 'min:0', 'max:'.self::MAX_COPIES_AT_ONCE],
        ], ['title.required' => 'Write the book\'s title.'], ['replacement_price' => 'price', 'isbn' => 'ISBN'])->validate();

        unset($data['copies']);

        return DB::transaction(function () use ($book, $shop, $data, $copies) {
            if ($book === null) {
                $book = new LibraryBook($data);
                $book->shop_id = $shop->id;
                $book->save();
            } else {
                $book->update($data);
            }

            if ($copies > 0) {
                self::addCopies($book, $copies);
            }

            return $book;
        });
    }

    /** @return list<LibraryCopy> the new copies, numbered on from the shop's last accession number */
    public static function addCopies(LibraryBook $book, int $count): array
    {
        if ($count < 1 || $count > self::MAX_COPIES_AT_ONCE) {
            throw ValidationException::withMessages(['copies' => 'Add between 1 and '.self::MAX_COPIES_AT_ONCE.' copies at a time.']);
        }

        return DB::transaction(function () use ($book, $count) {
            // The shop's running count, under a lock so two librarians never hand out the same number.
            $next = (int) LibraryCopy::withoutGlobalScopes()->where('shop_id', $book->shop_id)->lockForUpdate()->max('accession_no') + 1;
            $made = [];

            foreach (range(0, $count - 1) as $i) {
                $copy = new LibraryCopy(['library_book_id' => $book->id, 'accession_no' => $next + $i, 'status' => LibraryCopyStatus::Available]);
                $copy->shop_id = $book->shop_id;
                $copy->save();
                $made[] = $copy;
            }

            return $made;
        });
    }

    /** Worn out, given away: out of the library's stock, its history kept. */
    public static function withdraw(LibraryCopy $copy, ?string $note): void
    {
        if ($copy->status === LibraryCopyStatus::Issued) {
            throw ValidationException::withMessages(['copy' => $copy->reference().' is out on loan. Take it back first.']);
        }

        $copy->update(['status' => LibraryCopyStatus::Withdrawn, 'note' => filled($note) ? mb_substr(trim($note), 0, 255) : $copy->note]);
    }

    /** A withdrawn or lost copy found or put back: on the shelf again. */
    public static function restore(LibraryCopy $copy): void
    {
        if ($copy->status->inStock()) {
            throw ValidationException::withMessages(['copy' => $copy->reference().' is already in the library.']);
        }

        $copy->update(['status' => LibraryCopyStatus::Available]);
    }

    /** Deleted while it has never been lent; otherwise put away, so its history stays. */
    public static function remove(LibraryBook $book): bool
    {
        if (LibraryLoan::withoutGlobalScopes()->where('library_book_id', $book->id)->exists()) {
            if (LibraryCopy::withoutGlobalScopes()->where('library_book_id', $book->id)->where('status', LibraryCopyStatus::Issued->value)->exists()) {
                throw ValidationException::withMessages(['book' => 'A copy of this book is out on loan. Take it back first.']);
            }

            $book->update(['is_active' => false]);

            return false;
        }

        $book->delete();

        return true;
    }

    /** A copy of this shop by its accession number ("42", "0042", "Acc. 42"), or null. */
    public static function copyByNumber(int $shopId, string $number): ?LibraryCopy
    {
        $digits = preg_replace('/\D/', '', $number);

        return $digits === '' ? null : LibraryCopy::withoutGlobalScopes()->with(['book' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $shopId)->where('accession_no', (int) $digits)->first();
    }
}
