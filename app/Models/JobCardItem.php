<?php

namespace App\Models;

use App\Enums\JobItemKind;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One unit on a job card, with the details its kind asks for (JobItemKind::fields).
 * unit_ref is the unit's own number, cleaned up, so every job for the same unit
 * can be found again (App\Support\UnitHistory). It is kept in step on save.
 */
class JobCardItem extends Model
{
    use BelongsToShop;

    /** The detail keys that name one unit, best first: a serial never changes, a number plate can. */
    public const UNIT_REF_KEYS = ['serial', 'chassis_no', 'reg_no'];

    protected $fillable = ['shop_id', 'job_card_id', 'kind', 'label', 'details', 'problem', 'findings'];

    protected function casts(): array
    {
        return ['kind' => JobItemKind::class, 'details' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (JobCardItem $item) {
            $item->unit_ref = self::unitRefFrom($item->details ?? []);
        });
    }

    public function jobCard(): BelongsTo
    {
        return $this->belongsTo(JobCard::class)->withoutGlobalScopes();
    }

    public function displayLabel(): string
    {
        $key = $this->details['reg_no'] ?? $this->details['serial'] ?? null;

        return $this->label.(filled($key) ? ' ('.$key.')' : '');
    }

    /** @param array<string, mixed> $details */
    public static function unitRefFrom(array $details): ?string
    {
        foreach (self::UNIT_REF_KEYS as $key) {
            $ref = self::normalizeRef((string) ($details[$key] ?? ''));

            if ($ref !== null) {
                return $ref;
            }
        }

        return null;
    }

    /** "ab-12 345/x" and "AB12345X" are the same unit: case, spaces and separators don't count. */
    public static function normalizeRef(string $value): ?string
    {
        $ref = strtoupper((string) preg_replace('/[\s\-\/.\\\\_]+/', '', $value));

        return $ref === '' ? null : mb_substr($ref, 0, 60);
    }
}
