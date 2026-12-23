<?php

namespace App\Enums;

use App\Couriers\CourierProvider;
use App\Couriers\Providers\LeopardsProvider;
use App\Couriers\Providers\MnpProvider;
use App\Couriers\Providers\NetworkCourierProvider;
use App\Couriers\Providers\PostExProvider;
use App\Couriers\Providers\TcsProvider;
use App\Couriers\Providers\TraxProvider;
use LogicException;

/**
 * Pakistan's couriers. Each shop connects its OWN merchant account with a
 * courier; we call that courier's API with the shop's credentials and never
 * handle the courier's money.
 *
 * Only couriers with a provider class can be connected. A courier listed
 * without one would show as coming later, with the reason from unavailableReason().
 */
enum CourierKey: string
{
    case Leopards = 'leopards';
    case PostEx = 'postex';
    case Tcs = 'tcs';
    case Trax = 'trax';
    case MnP = 'mnp';
    /** A courier company that itself runs on HisabOKitab (Courier Network N3), connected with the key it gives its shipper. Named on the parcel. */
    case Network = 'hok_courier';
    /** Any other courier, named on the parcel (Shipment::courier_name). Typed in by hand only, never connected. */
    case Other = 'other';
    /** O6: the marketplace delivers its own orders and pays them out net of its fees, as a courier does. Never connected or typed in. */
    case Daraz = 'daraz';
    /** Food group: one of the shop's own staff delivering and bringing the cash back (RiderDeliveries). Never connected or typed in. */
    case OwnRider = 'own_rider';
    /** Food group P2: foodpanda delivers its own orders and pays out net of its fees, the Daraz way. Never connected or typed in. */
    case Foodpanda = 'foodpanda';

    public function label(): string
    {
        return match ($this) {
            self::Leopards => 'Leopards Courier',
            self::PostEx => 'PostEx',
            self::Tcs => 'TCS',
            self::Trax => 'Trax (Sonic)',
            self::MnP => 'M&P',
            self::Network => 'Courier on HisabOKitab',
            self::Other => 'Other courier',
            self::Daraz => 'Daraz',
            self::OwnRider => 'Own rider',
            self::Foodpanda => 'foodpanda',
        };
    }

    /** @return class-string<CourierProvider>|null */
    public function providerClass(): ?string
    {
        return match ($this) {
            self::Leopards => LeopardsProvider::class,
            self::PostEx => PostExProvider::class,
            self::Tcs => TcsProvider::class,
            self::Trax => TraxProvider::class,
            self::MnP => MnpProvider::class,
            self::Network => NetworkCourierProvider::class,
            default => null,
        };
    }

    /** One key, many companies: the parcel carries which (Shipment::courier_name). */
    public function isNamed(): bool
    {
        return $this === self::Other || $this === self::Network;
    }

    public function isAvailable(): bool
    {
        return $this->providerClass() !== null;
    }

    /** Why a courier can't be connected yet, in words for the shop. */
    public function unavailableReason(): ?string
    {
        return null;
    }

    /** The couriers listed under Settings › Couriers: every real one, ready or coming later. */
    public static function connectable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $courier) => ! in_array($courier, [self::Other, self::Daraz, self::OwnRider, self::Foodpanda], true)));
    }

    /** The couriers a parcel can be typed in for: every one but the marketplace, which books its own, the shop's own riders, and one that books itself here. */
    public static function typedIn(): array
    {
        return array_values(array_filter(self::cases(), fn (self $courier) => ! in_array($courier, [self::Daraz, self::OwnRider, self::Foodpanda, self::Network], true)));
    }

    /** @return array<int, self> */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $courier) => $courier->isAvailable()));
    }

    public function provider(): CourierProvider
    {
        $class = $this->providerClass() ?? throw new LogicException("{$this->label()} can't be connected yet.");

        return app($class);
    }
}
