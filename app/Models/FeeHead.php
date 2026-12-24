<?php

namespace App\Models;

use App\Enums\FeeFrequency;
use App\Models\Concerns\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A kind of fee (Tuition, Admission, Annual charges, Exam, Transport). How
 * much it is comes per class (ClassFee) or per student (StudentFee); when it
 * is charged comes from its frequency. A student's concession % applies only
 * to heads that say so (usually tuition).
 */
class FeeHead extends Model
{
    use BelongsToShop;

    public const MONTHS = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];

    protected $fillable = ['shop_id', 'name', 'frequency', 'months', 'per_credit_hour', 'concession_applies', 'teacher_share', 'for_transport', 'is_active', 'sort_order'];

    protected $attributes = ['per_credit_hour' => false, 'concession_applies' => false, 'teacher_share' => false, 'for_transport' => false, 'is_active' => true, 'sort_order' => 0];

    protected function casts(): array
    {
        return [
            'frequency' => FeeFrequency::class,
            'months' => 'array',
            // A semester fee charged per registered credit hour: the class amount is the rate.
            'per_credit_hour' => 'boolean',
            'concession_applies' => 'boolean',
            // Counts as tuition for subject teachers' fee share, when the school shares tuition (FeeShares).
            'teacher_share' => 'boolean',
            // The head transport routes bill under (TransportRoutes::head).
            'for_transport' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** Whether a voucher for this month (1-12) charges it by itself. One-off heads never do. */
    public function dueIn(int $month): bool
    {
        return match ($this->frequency) {
            FeeFrequency::Monthly => true,
            FeeFrequency::SetMonths => in_array($month, array_map('intval', $this->months ?? []), true),
            FeeFrequency::OneOff, FeeFrequency::PerSemester => false,
        };
    }

    /** "Every month", "Apr, Oct", "Once, added by hand". */
    public function whenLabel(): string
    {
        if ($this->frequency === FeeFrequency::PerSemester && $this->per_credit_hour) {
            return 'Each semester, per credit hour';
        }

        if ($this->frequency !== FeeFrequency::SetMonths) {
            return $this->frequency->label();
        }

        return collect($this->months ?? [])->map(fn ($m) => self::MONTHS[(int) $m] ?? null)->filter()->implode(', ') ?: 'No month chosen';
    }
}
