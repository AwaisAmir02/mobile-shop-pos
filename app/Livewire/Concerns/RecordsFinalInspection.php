<?php

namespace App\Livewire\Concerns;

use App\Actions\InspectionPlans;
use App\Actions\Inspections;
use App\Enums\CompanyTool;
use App\Enums\InspectionStage;
use App\Models\InspectionCheck;
use App\Models\Product;
use App\Models\ProductionRun;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * A completion form that also records a product's checks when made
 * (Quality): the checks are answered with the run, and a failed answer
 * stops nothing; rejects are still entered as rejects.
 */
trait RecordsFinalInspection
{
    /** @var array<int|string, string> check id => answer */
    public array $finalResults = [];

    /** @return Collection<int, InspectionCheck> */
    protected function finalChecks(?int $productId): Collection
    {
        if ($productId === null || ! Auth::user()->shop->usesTool(CompanyTool::Quality)) {
            return collect();
        }

        $product = Product::query()->find($productId);

        return $product !== null ? InspectionPlans::checks($product, InspectionStage::Final) : collect();
    }

    /** Runs $complete and records the checks with the run it made, as one. */
    protected function withFinalInspection(Closure $complete): ProductionRun
    {
        $run = DB::transaction(function () use ($complete) {
            $run = $complete();
            Inspections::recordFinal($run, $this->finalResults, Auth::id());

            return $run;
        });
        $this->finalResults = [];

        return $run;
    }
}
