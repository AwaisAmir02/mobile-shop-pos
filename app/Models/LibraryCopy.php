<?php

namespace App\Models;

use App\Enums\LibraryCopyStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One physical copy of a library book, known by its accession number. */
class LibraryCopy extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'library_book_id', 'accession_no', 'status', 'note'];

    protected $attributes = ['status' => 'available'];

    protected function casts(): array
    {
        return ['accession_no' => 'integer', 'status' => LibraryCopyStatus::class];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'library_book_id');
    }

    /** "Acc. 0042", the number on the book. */
    public function reference(): string
    {
        return 'Acc. '.str_pad((string) $this->accession_no, 4, '0', STR_PAD_LEFT);
    }
}
