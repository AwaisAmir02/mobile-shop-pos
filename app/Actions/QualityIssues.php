<?php

namespace App\Actions;

use App\Enums\QualityIssueStatus;
use App\Models\Inspection;
use App\Models\Product;
use App\Models\QualityIssue;
use App\Models\User;
use App\Models\Vendor;
use App\Support\BatchExpiry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The quality problem log: what went wrong, the cause, the action taken and who sees it through. */
final class QualityIssues
{
    /**
     * @param  array{title?: mixed, cause?: mixed, action?: mixed, productId?: mixed, vendorId?: mixed, responsibleId?: mixed, foundOn?: mixed, inspectionId?: mixed}  $fields
     */
    public static function save(int $shopId, ?QualityIssue $issue, array $fields, ?int $userId): QualityIssue
    {
        $title = mb_substr(trim((string) ($fields['title'] ?? '')), 0, 150);

        if ($title === '') {
            throw ValidationException::withMessages(['title' => 'Say what went wrong.']);
        }

        $foundOn = (string) ($fields['foundOn'] ?? '');

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $foundOn) || $foundOn > BatchExpiry::today()) {
            throw ValidationException::withMessages(['foundOn' => 'Enter the day it was found, today or earlier.']);
        }

        $attributes = [
            'title' => $title,
            'cause' => self::text($fields['cause'] ?? null),
            'action' => self::text($fields['action'] ?? null),
            'found_on' => $foundOn,
            'product_id' => self::owned(Product::class, $shopId, $fields['productId'] ?? null, 'productId'),
            'vendor_id' => self::owned(Vendor::class, $shopId, $fields['vendorId'] ?? null, 'vendorId'),
            'responsible_id' => self::owned(User::class, $shopId, $fields['responsibleId'] ?? null, 'responsibleId'),
        ];

        if ($issue !== null) {
            $issue->update($attributes);

            return $issue;
        }

        return DB::transaction(fn () => QualityIssue::create($attributes + [
            'shop_id' => $shopId, 'status' => QualityIssueStatus::Open, 'user_id' => $userId,
            'number' => (int) QualityIssue::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->max('number') + 1,
            'inspection_id' => self::owned(Inspection::class, $shopId, $fields['inspectionId'] ?? null, 'inspectionId'),
        ]));
    }

    public static function close(QualityIssue $issue): void
    {
        if (blank($issue->action)) {
            throw ValidationException::withMessages(['action' => 'Say what was done before closing it.']);
        }

        $issue->update(['status' => QualityIssueStatus::Closed, 'closed_at' => now()]);
    }

    public static function reopen(QualityIssue $issue): void
    {
        $issue->update(['status' => QualityIssueStatus::Open, 'closed_at' => null]);
    }

    private static function text(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 2000);
    }

    /** @param  class-string<Model>  $model */
    private static function owned(string $model, int $shopId, mixed $id, string $key): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $model::withoutGlobalScopes()->where('shop_id', $shopId)->whereKey((int) $id)->exists()
            ? (int) $id
            : throw ValidationException::withMessages([$key => 'Choose one from the list.']);
    }
}
