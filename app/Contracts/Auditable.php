<?php

namespace App\Contracts;

use App\Enums\AuditSubject;
use Illuminate\Database\Eloquent\Model;

/**
 * A record whose every view, print and change goes in the access log
 * (App\Support\AuditTrail). Implemented by an Eloquent model.
 */
interface Auditable
{
    public function auditSubject(): AuditSubject;

    /** The person the record is about (itself, for a person), so their whole trail is one query. */
    public function auditAbout(): ?Model;
}
