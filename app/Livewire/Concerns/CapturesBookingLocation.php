<?php

namespace App\Livewire\Concerns;

/**
 * Where the booker was when they booked an order (the office form and My
 * Route): the phone's browser fills $location (x-sales-orders.location) if
 * the booker allows it; nothing is recorded if they don't. Only checked to
 * be a real position, never required.
 */
trait CapturesBookingLocation
{
    /** @var array{lat?: mixed, lng?: mixed, accuracy?: mixed} */
    public array $location = [];

    /** @return array{lat: float, lng: float, accuracy: ?int}|null */
    protected function bookingLocation(): ?array
    {
        $lat = $this->location['lat'] ?? null;
        $lng = $this->location['lng'] ?? null;
        $accuracy = $this->location['accuracy'] ?? null;

        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return null;
        }

        return [
            'lat' => round((float) $lat, 7),
            'lng' => round((float) $lng, 7),
            'accuracy' => is_numeric($accuracy) && (float) $accuracy >= 0 ? (int) min(4000000, round((float) $accuracy)) : null,
        ];
    }
}
