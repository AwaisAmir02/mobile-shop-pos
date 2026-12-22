<?php

namespace App\Enums;

/**
 * Where a proposal stands (App\Actions\Proposals). Expired isn't stored: an
 * open proposal past its valid-until date reads as expired
 * (Proposal::isExpired) and can't be accepted until the date is moved.
 */
enum ProposalStatus: string
{
    case Open = 'open';
    /** The client accepted it on its private link; nothing on it changes after that. */
    case Accepted = 'accepted';
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Accepted => 'Accepted',
            self::Withdrawn => 'Withdrawn',
        };
    }

    /** The badge it shows as (x-ui.badge). */
    public function variant(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Accepted => 'success',
            self::Withdrawn => 'neutral',
        };
    }
}
