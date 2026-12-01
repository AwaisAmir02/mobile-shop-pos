<?php

namespace App\Console\Commands;

use App\ReportQueries\StockMovementHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Lists every product whose stock movements don't add up to its
 * stock (StockMovementHealth). Run right after going live: a sale that landed
 * between the backfill and the new code shows up here. Exit code 1 when any do.
 */
class StockHealth extends Command
{
    protected $signature = 'stock:health {--shop= : Limit to one shop id}';

    protected $description = 'Read-only check that every product\'s stock movements add up to its stock';

    public function handle(): int
    {
        $shopIds = $this->option('shop') ? [(int) $this->option('shop')] : DB::table('shops')->orderBy('id')->pluck('id')->all();
        $rows = [];

        foreach ($shopIds as $shopId) {
            foreach ((new StockMovementHealth((int) $shopId))->mismatches() as $row) {
                $rows[] = [$shopId, $row->product_id, $row->name, $row->stock, $row->logged, $row->difference];
            }
        }

        if ($rows === []) {
            $this->info('Every product\'s stock movements add up to its stock.');

            return self::SUCCESS;
        }

        $this->table(['Shop', 'Product', 'Name', 'Stock', 'Movements add up to', 'Difference'], $rows);

        return self::FAILURE;
    }
}
