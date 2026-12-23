<?php

namespace App\Models;

use App\Enums\EnquiryOutcome;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\Gender;
use App\Models\Concerns\BelongsToShop;
use App\Support\BatchExpiry;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Someone who asked before buying (SharedTool::Enquiries, App\Actions\Enquiries):
 * who they are, what they asked about, who follows up and when, until it is
 * won (outcome: the business's own first document) or lost with a reason.
 * No customer record is needed until it is won. Not branch-scoped: it
 * moves no stock and no money. A school's admission enquiry also names the
 * child and the class applied for (student_*, school_class_id), filled in
 * at the desk or by the parent on the online admission form.
 */
class Enquiry extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'number', 'name', 'business_name', 'phone', 'interest', 'student_name', 'student_dob', 'student_gender', 'school_class_id',
        'source', 'route_id', 'assigned_to', 'next_follow_up_on', 'note', 'status', 'lost_reason', 'closed_at', 'customer_id', 'outcome', 'outcome_id', 'user_id'];

    protected $attributes = ['status' => 'open', 'source' => 'walk_in'];

    protected static function booted(): void
    {
        static::saving(function (Enquiry $enquiry) {
            $enquiry->phone_normalized = filled($enquiry->phone) ? PhoneNumber::normalize($enquiry->phone) : null;
        });
    }

    protected function casts(): array
    {
        return [
            'status' => EnquiryStatus::class,
            'source' => EnquirySource::class,
            'outcome' => EnquiryOutcome::class,
            'next_follow_up_on' => 'date',
            'student_dob' => 'date',
            'student_gender' => Gender::class,
            'closed_at' => 'datetime',
        ];
    }

    public function reference(): string
    {
        return 'ENQ-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** The name a list shows: the business, with the person after it when both are known. */
    public function displayName(): string
    {
        return filled($this->business_name) ? $this->business_name.' ('.$this->name.')' : $this->name;
    }

    public function isOpen(): bool
    {
        return $this->status === EnquiryStatus::Open;
    }

    /** Open with a follow-up date of today or earlier (Pakistan time). */
    public function isDue(): bool
    {
        return $this->isOpen() && $this->next_follow_up_on !== null && $this->next_follow_up_on->toDateString() <= BatchExpiry::today();
    }

    /** The document a won enquiry became, or null (not won, or that document is gone). */
    public function outcomeDocument(): ?Model
    {
        if ($this->outcome === null || $this->outcome_id === null) {
            return null;
        }

        return $this->outcome->modelClass()::query()->find($this->outcome_id);
    }

    public function followUps(): HasMany
    {
        return $this->hasMany(EnquiryFollowUp::class)->latest('id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** The class a school's applicant applied for. */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** The beat a distributor's prospect is on. Not route(), which reads like the URL helper. */
    public function deliveryRoute(): BelongsTo
    {
        return $this->belongsTo(DeliveryRoute::class, 'route_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Open enquiries whose follow-up date is today or earlier. */
    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', EnquiryStatus::Open->value)
            ->whereNotNull('next_follow_up_on')
            ->where('next_follow_up_on', '<=', BatchExpiry::today());
    }

    /**
     * The follow-ups due that one person should be told about (the menu
     * badge): the owner, every one; anyone else, those given to them and
     * those given to no one.
     */
    public function scopeDueFor(Builder $query, User $user): Builder
    {
        return $query->due()->when(! $user->is_owner, fn ($q) => $q->where(fn ($q) => $q->where('assigned_to', $user->id)->orWhereNull('assigned_to')));
    }
}
