<?php

namespace App\Enums;

enum WriteOffReason: string
{
    case Expired = 'expired';
    case Damaged = 'damaged';
    case Lost = 'lost';
    case CountCorrection = 'count_correction';
    case Other = 'other';
    // Food group: kept apart so food cost reads them separately. Offered only to food shops (offeredTo).
    case Wastage = 'wastage';
    case StaffMeal = 'staff_meal';
    case Complimentary = 'complimentary';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'Expired',
            self::Damaged => 'Damaged',
            self::Lost => 'Lost or stolen',
            self::CountCorrection => 'Count correction',
            self::Other => 'Other',
            self::Wastage => 'Kitchen wastage',
            self::StaffMeal => 'Staff meal',
            self::Complimentary => 'Given free (complimentary)',
        };
    }

    /**
     * The reasons a shop picks from: the food ones only for a food business,
     * so every other shop's write-off form is as it was.
     *
     * @return list<self>
     */
    /**
     * Why stock goes up on Adjust stock (StockAdjustments): a count that found
     * more, or something else, said in the note.
     *
     * @return list<self>
     */
    public static function forIncrease(): array
    {
        return [self::CountCorrection, self::Other];
    }

    public static function offeredTo(?\App\Models\Shop $shop): array
    {
        $food = [self::Wastage, self::StaffMeal, self::Complimentary];

        return $shop?->isFood() ? self::cases() : array_values(array_filter(self::cases(), fn (self $reason) => ! in_array($reason, $food, true)));
    }
}
