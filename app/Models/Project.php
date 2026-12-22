<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An agency's client project (Company group P1, App\Actions\Projects): its
 * value is its milestones, each billed as an invoice of its own when it is
 * reached. What has been billed and paid is read from those invoices.
 */
class Project extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'number', 'customer_id', 'name', 'status', 'starts_on', 'due_on', 'note', 'user_id', 'completed_at', 'cancelled_at', 'cancel_reason',
        'currency', 'exchange_rate', 'client_approval_required', 'files_warned_at', 'hourly_rate',
    ];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'starts_on' => 'date',
            'due_on' => 'date',
            // Billed only once the client approves; when the owner was told its files will go.
            'client_approval_required' => 'boolean',
            'files_warned_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            // Company group P2: a project billed in a foreign currency (its milestones are in it).
            'currency' => \App\Enums\Currency::class,
            'exchange_rate' => 'decimal:4',
            // What an hour not on a milestone bills, in the same currency.
            'hourly_rate' => 'decimal:2',
        ];
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('position')->orderBy('id');
    }

    /** The invoices made from its hours. */
    public function hourBills(): HasMany
    {
        return $this->hasMany(ProjectHourBill::class)->orderBy('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(ProjectTask::class);
    }

    public function deliverables(): HasMany
    {
        return $this->hasMany(Deliverable::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Who works on it: the staff records on its team (Projects::setTeam). */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'project_members')->orderBy('name');
    }

    /** An amount in the project's currency: "USD 1,000.00" or "Rs 1,000.00". */
    public function money(float|string|null $amount): string
    {
        return $this->currency !== null ? $this->currency->format($amount) : 'Rs '.number_format((float) $amount, 2);
    }

    /** PRJ-0003. */
    public function reference(): string
    {
        return 'PRJ-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isActive(): bool
    {
        return $this->status === ProjectStatus::Active;
    }
}
