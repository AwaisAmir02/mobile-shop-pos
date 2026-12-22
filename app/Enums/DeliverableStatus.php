<?php

namespace App\Enums;

/** What the client has said about a deliverable's latest version (App\Actions\Deliverables). */
enum DeliverableStatus: string
{
    case Waiting = 'waiting';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';

    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Waiting for client',
            self::ChangesRequested => 'Changes requested',
            self::Approved => 'Approved',
        };
    }

    /** The badge it shows as (x-ui.badge). */
    public function variant(): string
    {
        return match ($this) {
            self::Waiting => 'info',
            self::ChangesRequested => 'warning',
            self::Approved => 'success',
        };
    }
}
