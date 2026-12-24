<?php

namespace App\Models;

use App\Enums\AmcCover;
use App\Enums\AmcStanding;
use App\Enums\JobCardStatus;
use App\Enums\JobItemKind;
use App\Enums\RecordStatus;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An annual maintenance contract on one of a customer's units (App\Actions\AmcContracts).
 * It covers jobs once its bill is made, between its dates, until its visits run out.
 */
class AmcContract extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'customer_id', 'unit_kind', 'unit_label', 'unit_details', 'starts_on', 'ends_on', 'visits_included',
        'covers', 'price', 'sale_id', 'status', 'notes', 'user_id', 'cancelled_at',
    ];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'unit_kind' => JobItemKind::class,
            'unit_details' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'visits_included' => 'integer',
            'covers' => 'array',
            'price' => 'decimal:2',
            'status' => RecordStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function jobCards(): HasMany
    {
        return $this->hasMany(JobCard::class)->orderByDesc('id');
    }

    public function number(): string
    {
        return 'AMC-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    /** @return list<AmcCover> */
    public function coverList(): array
    {
        return array_values(array_filter(array_map(fn ($v) => AmcCover::tryFrom((string) $v), (array) $this->covers)));
    }

    public function coversPart(AmcCover $cover): bool
    {
        return in_array($cover, $this->coverList(), true);
    }

    /** Jobs billed under it (a job counts as a visit once its bill is made). */
    public function visitsUsed(): int
    {
        return $this->visits_used ?? JobCard::where('amc_contract_id', $this->id)->where('status', JobCardStatus::Delivered->value)->count();
    }

    /** Loads visits used for a list in one query (withVisitsUsed()). */
    public function scopeWithVisitsUsed(Builder $query): void
    {
        $query->withCount(['jobCards as visits_used' => fn ($q) => $q->where('status', JobCardStatus::Delivered->value)]);
    }

    public function visitsLeft(): ?int
    {
        return $this->visits_included === null ? null : max(0, $this->visits_included - $this->visitsUsed());
    }

    public function standing(?Carbon $on = null): AmcStanding
    {
        $on ??= now('Asia/Karachi')->startOfDay();

        return match (true) {
            $this->status === RecordStatus::Cancelled => AmcStanding::Cancelled,
            $this->sale_id === null => AmcStanding::NotBilled,
            $on->lt($this->starts_on) => AmcStanding::NotStarted,
            $on->gt($this->ends_on) => AmcStanding::Expired,
            $this->visitsLeft() === 0 => AmcStanding::UsedUp,
            default => AmcStanding::Active,
        };
    }

    /** "Make & model: Haier · Serial no.: 4471", the details its kind asks for. */
    public function unitDetailsLine(): string
    {
        return collect($this->unit_kind->fields())->map(fn ($label, $key) => filled($this->unit_details[$key] ?? null) ? $label.': '.$this->unit_details[$key] : null)
            ->filter()->implode(' · ');
    }

    /** "Haier 1.5 ton split (4471)" for lists and the bill line. */
    public function unitLine(): string
    {
        $ref = collect(['serial', 'reg_no', 'chassis_no'])->map(fn ($k) => $this->unit_details[$k] ?? null)->filter()->first();

        return $this->unit_label.($ref ? " ({$ref})" : '');
    }
}
