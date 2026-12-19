<?php

namespace App\Enums;

/**
 * A shop's account status as HisabOKitab sets it (App\Actions\ShopLifecycle),
 * read from shops.deactivated_at and shops.closed_at, never stored itself.
 * Not to be confused with subscription_status, which is billing: paid
 * (Active) or not paid yet / on trial (Inactive).
 *
 * - Active: normal.
 * - Inactive: a pause. Nobody at the shop can sign in, and HisabOKitab sends
 *   it no renewal reminders. Everything else keeps running (its customers'
 *   pages, store sync, WhatsApp, reminders), so switching back loses nothing.
 * - Closed: everything stops: sign-in, scheduled work, public pages and
 *   links, store and device connections. Its open bill is cancelled. It
 *   leaves the shops list, and can be reopened or deleted for good.
 */
enum ShopStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Inactive => 'Inactive',
            self::Closed => 'Closed',
        };
    }

    /** x-ui.badge variant */
    public function badge(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Inactive => 'warning',
            self::Closed => 'danger',
        };
    }

    /** What its users are told when they try to sign in. */
    public function signInMessage(): ?string
    {
        return match ($this) {
            self::Active => null,
            self::Inactive => 'This business’s account is paused, so nobody can sign in for now. Contact HisabOKitab support to switch it back on.',
            self::Closed => 'This business’s account is closed. Contact HisabOKitab support if you think this is a mistake.',
        };
    }
}
