<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\ProposalStatus;
use App\Models\Concerns\BelongsToShop;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An agency's proposal, or scope of work (App\Actions\Proposals): what will
 * be done, section by section, for how much and by when, sent as a private
 * link the client accepts on. It is for a
 * customer, or for someone who isn't one yet; either way who it is for is
 * written on it (client_*), so it reads the same if the customer changes.
 * It moves no stock and no money.
 */
class Proposal extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'number', 'title', 'customer_id', 'enquiry_id', 'client_name', 'client_business', 'client_phone', 'client_email',
        'intro', 'terms', 'currency', 'due_on', 'valid_until', 'status', 'token', 'user_id', 'withdrawn_at', 'project_id',
        // The record of its acceptance: what the client typed, the day in Pakistan, where from and when.
        'accepted_name', 'accepted_on', 'accepted_ip', 'accepted_at',
    ];

    protected $attributes = ['status' => 'open'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return [
            'status' => ProposalStatus::class,
            'currency' => Currency::class,
            'due_on' => 'date',
            'valid_until' => 'date',
            'accepted_on' => 'date',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ProposalSection::class)->orderBy('position')->orderBy('id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** PRO-0007. */
    public function reference(): string
    {
        return 'PRO-'.str_pad((string) $this->number, 4, '0', STR_PAD_LEFT);
    }

    /** The business, with the person after it when both are known. */
    public function clientLabel(): string
    {
        return filled($this->client_business) ? $this->client_business.' ('.$this->client_name.')' : $this->client_name;
    }

    public function isOpen(): bool
    {
        return $this->status === ProposalStatus::Open;
    }

    /** Open, and its valid-until date has passed: the link can't be accepted on until the date is moved. */
    public function isExpired(): bool
    {
        return $this->isOpen() && $this->valid_until !== null && $this->valid_until->toDateString() < BatchExpiry::today();
    }

    public function statusLabel(): string
    {
        return $this->isExpired() ? 'Expired' : $this->status->label();
    }

    /** What its priced sections come to, before any sales tax. */
    public function total(): float
    {
        return round((float) $this->sections->sum('amount'), 2);
    }

    /** An amount in the proposal's currency: "USD 1,000.00" or "Rs 1,000.00". */
    public function money(float|string|null $amount): string
    {
        return $this->currency !== null ? $this->currency->format($amount) : 'Rs '.number_format((float) $amount, 2);
    }

    public function link(): string
    {
        return route('proposal.show', $this->token);
    }

    /**
     * What the client is agreeing to, as a fingerprint. The page they read
     * sends it back with their name, so a proposal changed in the meantime
     * can't be accepted unread (Proposals::accept).
     */
    public function version(): string
    {
        return hash('sha256', json_encode([
            $this->title, $this->client_name, $this->client_business, $this->intro, $this->terms, $this->currency?->value,
            $this->due_on?->toDateString(), $this->valid_until?->toDateString(),
            $this->sections->map(fn (ProposalSection $s) => [$s->title, $s->body, $s->amount])->all(),
        ], JSON_THROW_ON_ERROR));
    }
}
