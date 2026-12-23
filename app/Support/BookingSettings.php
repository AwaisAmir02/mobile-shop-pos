<?php

namespace App\Support;

use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * How a shop's public booking page offers times (shops.booking_settings):
 * opening hours per ISO weekday (1 Monday … 7 Sunday, null = closed), the
 * slot length, how much notice a booking needs, how many days ahead it
 * opens, and how long a freed place is held for the next person waiting.
 * Shop times are Asia/Karachi; appointments store UTC.
 */
final class BookingSettings
{
    public const TIMEZONE = 'Asia/Karachi';

    public const SLOTS = [15, 30, 45, 60];

    public const DEFAULT_HOURS = ['open' => '10:00', 'close' => '20:00'];

    /**
     * @param  array<int, ?array{open: string, close: string}>  $hours
     */
    public function __construct(
        public readonly array $hours,
        public readonly int $slotMinutes,
        public readonly int $noticeMinutes,
        public readonly int $daysAhead,
        public readonly int $holdMinutes,
    ) {
    }

    public static function for(Shop $shop): self
    {
        $saved = is_array($shop->booking_settings) ? $shop->booking_settings : [];
        $hours = [];

        foreach (range(1, 7) as $day) {
            $row = array_key_exists((string) $day, $saved['hours'] ?? []) ? $saved['hours'][(string) $day] : ($day === 7 ? null : self::DEFAULT_HOURS);
            $hours[$day] = is_array($row) && self::isTime($row['open'] ?? null) && self::isTime($row['close'] ?? null) && $row['open'] < $row['close']
                ? ['open' => $row['open'], 'close' => $row['close']]
                : null;
        }

        return new self(
            $hours,
            in_array((int) ($saved['slot_minutes'] ?? 30), self::SLOTS, true) ? (int) ($saved['slot_minutes'] ?? 30) : 30,
            max(0, min(2880, (int) ($saved['notice_minutes'] ?? 120))),
            max(1, min(60, (int) ($saved['days_ahead'] ?? 14))),
            max(15, min(1440, (int) ($saved['hold_minutes'] ?? 60))),
        );
    }

    /**
     * Checks and saves what the owner set.
     *
     * @param  array<int|string, array{closed?: bool, open?: ?string, close?: ?string}>  $hours
     */
    public static function save(Shop $shop, array $hours, int $slotMinutes, int $noticeMinutes, int $daysAhead, int $holdMinutes): void
    {
        $clean = [];

        foreach (range(1, 7) as $day) {
            $row = $hours[$day] ?? $hours[(string) $day] ?? [];

            if (! empty($row['closed'])) {
                $clean[(string) $day] = null;

                continue;
            }

            if (! self::isTime($row['open'] ?? null) || ! self::isTime($row['close'] ?? null) || $row['open'] >= $row['close']) {
                throw ValidationException::withMessages(["hours.{$day}" => 'Give an opening time before the closing time, or mark the day closed.']);
            }

            $clean[(string) $day] = ['open' => $row['open'], 'close' => $row['close']];
        }

        if (! in_array($slotMinutes, self::SLOTS, true)) {
            throw ValidationException::withMessages(['slotMinutes' => 'Choose a slot length.']);
        }

        $shop->forceFill(['booking_settings' => [
            'hours' => $clean,
            'slot_minutes' => $slotMinutes,
            'notice_minutes' => max(0, min(2880, $noticeMinutes)),
            'days_ahead' => max(1, min(60, $daysAhead)),
            'hold_minutes' => max(15, min(1440, $holdMinutes)),
        ]])->save();
    }

    /** The page's address part, made once (a new one breaks old links: rotate()). */
    public static function token(Shop $shop): string
    {
        if ($shop->booking_token === null) {
            $shop->forceFill(['booking_token' => Str::random(32)])->save();
        }

        return $shop->booking_token;
    }

    public static function rotate(Shop $shop): string
    {
        $shop->forceFill(['booking_token' => Str::random(32)])->save();

        return $shop->booking_token;
    }

    public static function pageUrl(Shop $shop): string
    {
        return route('booking.show', self::token($shop));
    }

    /** @return ?array{open: CarbonImmutable, close: CarbonImmutable} the day's hours, in shop time */
    public function hoursOn(CarbonImmutable $day): ?array
    {
        $row = $this->hours[$day->isoWeekday()] ?? null;

        if ($row === null) {
            return null;
        }

        return ['open' => $day->setTimeFromTimeString($row['open']), 'close' => $day->setTimeFromTimeString($row['close'])];
    }

    /** The first moment a booking may start, and the last day bookings are open. */
    public function earliest(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->addMinutes($this->noticeMinutes);
    }

    public function lastDay(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE)->startOfDay()->addDays($this->daysAhead - 1);
    }

    private static function isTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }
}
