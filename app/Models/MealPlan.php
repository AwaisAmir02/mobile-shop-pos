<?php

namespace App\Models;

use App\Enums\MealPlanCycle;
use App\Enums\MealPlanPricing;
use App\Enums\MealPlanStatus;
use App\Models\Concerns\BelongsToShop;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A tiffin plan or a bakery's standing order (App\Actions\MealPlans): the
 * same delivery to one customer on set weekdays, billed each period by
 * App\Actions\MealPlanBilling. Its lines may differ by weekday.
 */
class MealPlan extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'customer_id', 'name', 'weekdays', 'cycle', 'pricing', 'cycle_price', 'starts_on', 'ends_on', 'status',
        'delivery_address', 'delivery_time', 'note', 'bill_error', 'user_id',
    ];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'weekdays' => 'array', 'cycle' => MealPlanCycle::class, 'pricing' => MealPlanPricing::class, 'cycle_price' => 'decimal:2',
            'starts_on' => 'date', 'ends_on' => 'date', 'status' => MealPlanStatus::class,
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(MealPlanItem::class)->orderByRaw('weekday IS NOT NULL')->orderBy('weekday')->orderBy('id');
    }

    public function skips(): HasMany
    {
        return $this->hasMany(MealPlanSkip::class)->orderBy('skip_on');
    }

    public function bills(): HasMany
    {
        return $this->hasMany(MealPlanBill::class)->orderByDesc('period_start');
    }

    public function isActive(): bool
    {
        return $this->status === MealPlanStatus::Active;
    }

    /** Whether it delivers on a day: a weekday of its own, inside its dates. Skips are not looked at. */
    public function runsOn(CarbonImmutable $day): bool
    {
        return in_array($day->dayOfWeekIso, array_map('intval', $this->weekdays ?? []), true)
            && $day->toDateString() >= $this->starts_on->toDateString()
            && ($this->ends_on === null || $day->toDateString() <= $this->ends_on->toDateString());
    }

    /** "Mon, Tue, Wed" or "Every day". */
    public function weekdaysLabel(): string
    {
        $days = array_map('intval', $this->weekdays ?? []);
        sort($days);

        return count($days) === 7 ? 'Every day' : implode(', ', array_map(fn (int $d) => self::dayName($d), $days));
    }

    public static function dayName(int $isoDay): string
    {
        return ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][$isoDay] ?? '';
    }
}
