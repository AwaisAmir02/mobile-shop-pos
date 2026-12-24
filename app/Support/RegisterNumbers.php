<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * The running number of a hospital register line ("ER-000012", "DR-000003"),
 * the admission number's pattern: the shop's last one plus one, read under a
 * lock, so call it inside the transaction that saves the line.
 */
final class RegisterNumbers
{
    /** @param  class-string<Model>  $model */
    public static function next(string $model, string $column, string $prefix, int $shopId): string
    {
        $last = $model::withoutGlobalScopes()->where('shop_id', $shopId)->lockForUpdate()->orderByDesc('id')->value($column);

        return $prefix.'-'.str_pad((string) ((int) substr((string) $last, strlen($prefix) + 1) + 1), 6, '0', STR_PAD_LEFT);
    }
}
