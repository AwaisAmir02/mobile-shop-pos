<?php

namespace App\Support;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Enums\AuditSubject;
use App\Models\AccessLog;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Who viewed, printed, changed or shared a sensitive record, and when: the
 * one way into the access log (App\Models\AccessLog). Not tied to one kind of
 * business: a record joins by implementing App\Contracts\Auditable, and its
 * screens call record() where it is opened, printed, changed or shared.
 *
 * A screen logs a view once, when it is opened (mount), never on every
 * Livewire refresh. Nothing here ever updates or removes a line.
 */
final class AuditTrail
{
    /**
     * @param  Model&Auditable  $subject
     * @param  ?string  $actor  who it was when no one is signed in ("Patient (own link)")
     */
    public static function record(Auditable $subject, AccessAction $action, ?string $detail = null, ?User $user = null, ?string $actor = null): AccessLog
    {
        $user ??= $actor === null ? Auth::user() : null;
        $about = $subject->auditAbout();

        $line = new AccessLog([
            'user_id' => $user?->id,
            'actor' => mb_substr($actor ?? $user?->name ?? 'System', 0, 100),
            'action' => $action,
            'subject_type' => $subject->auditSubject(),
            'subject_id' => $subject->getKey(),
            'about_type' => $about instanceof Auditable ? $about->auditSubject() : null,
            'about_id' => $about?->getKey(),
            'detail' => $detail === null ? null : mb_substr($detail, 0, 150),
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
        $line->shop_id = $subject->getAttribute('shop_id');
        $line->save();

        return $line;
    }

    /** A shop-wide change to who may see the records, logged against the shop itself. */
    public static function recordSetting(Shop $shop, string $detail, User $user): AccessLog
    {
        $line = new AccessLog([
            'user_id' => $user->id,
            'actor' => mb_substr($user->name, 0, 100),
            'action' => AccessAction::AccessChanged,
            'subject_type' => AuditSubject::Setting,
            'subject_id' => $shop->id,
            'detail' => mb_substr($detail, 0, 150),
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
        $line->shop_id = $shop->id;
        $line->save();

        return $line;
    }

    /** @return Builder<AccessLog> the shop's access setting changes, newest first */
    public static function settings(Shop $shop): Builder
    {
        return AccessLog::withoutGlobalScopes()->where('shop_id', $shop->id)->where('subject_type', AuditSubject::Setting->value)
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * Everything logged about one person, newest first.
     *
     * @param  Model&Auditable  $person
     * @return Builder<AccessLog>
     */
    public static function about(Auditable $person): Builder
    {
        return AccessLog::withoutGlobalScopes()
            ->where('shop_id', $person->getAttribute('shop_id'))
            ->where('about_type', $person->auditSubject()->value)
            ->where('about_id', $person->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
