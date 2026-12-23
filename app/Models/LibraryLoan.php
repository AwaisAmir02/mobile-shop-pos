<?php

namespace App\Models;

use App\Enums\LibraryLoanStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A copy lent to a student (App\Actions\LibraryLoans). While it is out, its
 * fine so far is worked out from the shop's rules (LibraryRules::fineFor);
 * when it comes back the late days and fine are fixed here and the fine waits
 * on the family's next fee voucher as a FeeCharge (fine_charge_id).
 */
class LibraryLoan extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'library_copy_id', 'library_book_id', 'student_id', 'issued_on', 'due_on', 'returned_on', 'status', 'renewals',
        'late_days', 'fine_amount', 'lost_charge', 'fine_charge_id', 'lost_charge_id', 'issued_by', 'returned_by'];

    protected $attributes = ['status' => 'issued', 'renewals' => 0, 'late_days' => 0, 'fine_amount' => 0, 'lost_charge' => 0];

    protected function casts(): array
    {
        return [
            'status' => LibraryLoanStatus::class,
            'issued_on' => 'date',
            'due_on' => 'date',
            'returned_on' => 'date',
            'renewals' => 'integer',
            'late_days' => 'integer',
            'fine_amount' => 'decimal:2',
            'lost_charge' => 'decimal:2',
        ];
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryCopy::class, 'library_copy_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'library_book_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function fineCharge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fine_charge_id');
    }

    public function isOut(): bool
    {
        return $this->status === LibraryLoanStatus::Issued;
    }

    /** Out and past its due date (Pakistan time). */
    public function isOverdue(string $today): bool
    {
        return $this->isOut() && $this->due_on->toDateString() < $today;
    }
}
