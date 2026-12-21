<?php

namespace App\Models\Scopes;

use App\Support\CourierNetwork;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * In a courier network a branch sees its own parcels, riders and cash, and
 * whoever may see every branch sees everyone's (Courier Network N1). A parcel is a branch's
 * own if it was booked there, is there now, or is delivered from there, so it
 * has several columns. Does nothing for a local courier, whose branches
 * share one list (owner, 2026-12-21).
 */
class CourierBranchScope implements Scope
{
    /** @param  list<string>  $columns */
    public function __construct(private readonly array $columns = ['branch_id']) {}

    public function apply(Builder $builder, Model $model): void
    {
        $branchId = CourierNetwork::viewingBranchId();

        if ($branchId !== null) {
            $builder->where(function (Builder $query) use ($model, $branchId) {
                foreach ($this->columns as $column) {
                    $query->orWhere($model->qualifyColumn($column), $branchId);
                }
            });
        }
    }
}
