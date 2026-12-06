<?php

namespace App\Models;

use App\Enums\ProjectStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An agency's client project (Company group P1, App\Actions\Projects): its
 * value is its milestones, each billed as an invoice of its own when it is
 * reached. What has been billed and paid is read from those invoices.
 */
class Project extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'number', 'customer_id', 'name', 'status', 'starts_on', 'due_on', 'note', 'user_id', 'completed_at', 'cancelled_at', 'cancel_reason', 'currency', 'exchange_rate'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'status' => ProjectStatus::class,
            'starts_on' => 'date',
            'due_on' => 'date',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            // Company group P2: a project billed in a foreign currency (its milestones are in it).
            'currency' => \App\Enums\Currency::class,
            'exchange_rate' => 'decimal:4',
        ];
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(ProjectMilestone::class)->orderBy('position')->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** PRJ-0003. */
    /** An amount in the project's currency: "USD 1,000.00" or "Rs 1,000.00". */
    public function money(float|string|null $amount): string
    {
        return $this->currency !== null ? $this->currency->format($amount) : 'Rs '.number_format((float) $amount, 2);
    }

    public function reference(): string
    {
        return 'PRJ-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    public function isActive(): bool
    {
        return $this->status === ProjectStatus::Active;
    }
}
