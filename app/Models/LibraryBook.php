<?php

namespace App\Models;

use App\Enums\LibraryCopyStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A title in the school library's catalogue (App\Actions\LibraryBooks). The
 * physical books are its copies, each with its own accession number; a
 * student borrows a copy.
 */
class LibraryBook extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'title', 'author', 'isbn', 'publisher', 'category', 'shelf', 'replacement_price', 'is_active'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['replacement_price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function copies(): HasMany
    {
        return $this->hasMany(LibraryCopy::class)->orderBy('accession_no');
    }

    /** Copies still in the library's stock (on the shelf or out on loan). */
    public function stockCopies(): HasMany
    {
        return $this->hasMany(LibraryCopy::class)->whereIn('status', [LibraryCopyStatus::Available->value, LibraryCopyStatus::Issued->value]);
    }

    public function availableCopies(): HasMany
    {
        return $this->hasMany(LibraryCopy::class)->where('status', LibraryCopyStatus::Available->value)->orderBy('accession_no');
    }

    /** "Title, by Author". */
    public function label(): string
    {
        return filled($this->author) ? $this->title.', by '.$this->author : $this->title;
    }
}
