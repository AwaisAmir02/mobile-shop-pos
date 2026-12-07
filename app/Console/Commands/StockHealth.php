<?php

namespace App\Console\Commands;

use App\ReportQueries\StockMovementHealth;
use App\Support\Quantity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only. Runs the three StockMovementHealth checks: every product's stock
 * movements add up to its stock; its batches hold exactly its stock; and at
 * each branch its running balance in the log matches the batches there. Run
 * right after going live: a sale that landed between the backfill and the new
 * code shows up here. Exit code 1 when anything is out of step.
 */
class StockHealth extends Command
{
    protected $signature = 'stock:health {--shop= : Limit to one shop id}';

    protected $description = 'Read-only check that stock, its movements, its batches and each branch\'s stock all agree';

    public function handle(): int
    {
        $shopIds = $this->option('shop') ? [(int) $this->option('shop')] : DB::table('shops')->orderBy('id')->pluck('id')->all();
        $log = [];
        $uncovered = [];
        $branches = [];

        foreach ($shopIds as $shopId) {
            $health = new StockMovementHealth((int) $shopId);

            foreach ($health->mismatches() as $row) {
                $log[] = [$shopId, $row->product_id, $row->name, Quantity::plain($row->stock), Quantity::plain($row->logged), Quantity::plain($row->difference)];
            }

            foreach ($health->uncovered() as $row) {
                $uncovered[] = [$shopId, $row->product_id, $row->name, Quantity::plain($row->stock), Quantity::plain($row->in_batches), Quantity::plain($row->difference)];
            }

            foreach ($health->branchMismatches() as $row) {
                $branches[] = [$shopId, $row->product_id, $row->name, $row->branch, Quantity::plain($row->logged), Quantity::plain($row->in_batches), Quantity::plain($row->difference)];
            }
        }

        if ($log === [] && $uncovered === [] && $branches === []) {
            $this->info('Every product\'s stock movements add up to its stock, its batches hold exactly that stock, and every branch\'s stock matches the log.');

            return self::SUCCESS;
        }

        if ($log !== []) {
            $this->warn('Stock movements that don\'t add up to the stock:');
            $this->table(['Shop', 'Product', 'Name', 'Stock', 'Movements add up to', 'Difference'], $log);
        }

        if ($uncovered !== []) {
            $this->warn('Stock its batches don\'t hold exactly:');
            $this->table(['Shop', 'Product', 'Name', 'Stock', 'In batches', 'Difference'], $uncovered);
        }

        if ($branches !== []) {
            $this->warn('Branch stock out of step with the log:');
            $this->table(['Shop', 'Product', 'Name', 'Branch', 'Log says', 'Batches hold', 'Difference'], $branches);
        }

        return self::FAILURE;
    }
}
