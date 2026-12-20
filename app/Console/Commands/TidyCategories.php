<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Services\LeftoverCategories;
use Illuminate\Console\Command;

/**
 * Removes Mobile Phone, Accessory and their default sub-categories from shops
 * that aren't mobile shops, wherever nothing uses them (LeftoverCategories).
 * Only lists what it would do unless --force is given. Safe to run again.
 */
class TidyCategories extends Command
{
    protected $signature = 'shops:tidy-categories {--shop= : Limit to one shop id} {--force : Remove them; without it nothing is changed}';

    protected $description = 'Remove unused mobile-shop categories from shops of other kinds, listing any still in use';

    public function handle(LeftoverCategories $leftovers): int
    {
        $force = (bool) $this->option('force');
        $removed = 0;
        $kept = [];

        Shop::query()->when($this->option('shop'), fn ($q, $id) => $q->whereKey((int) $id))->orderBy('id')->each(function (Shop $shop) use ($leftovers, $force, &$removed, &$kept) {
            $result = $leftovers->tidy($shop, dryRun: ! $force);
            $removed += count($result['removed']);

            if ($result['removed'] !== []) {
                $this->line("#{$shop->id} {$shop->name}: ".($force ? 'removed ' : 'would remove ').implode(', ', $result['removed']));
            }

            foreach ($result['kept'] as $name => $reason) {
                $kept[] = [$shop->id, $shop->name, $shop->business_category?->label(), $name, $reason];
            }
        });

        if ($kept !== []) {
            $this->newLine();
            $this->warn('Left alone, because something uses them:');
            $this->table(['Shop', 'Name', 'Type', 'Category', 'Why'], $kept);
        }

        $this->newLine();
        $this->info($removed === 0 ? 'Nothing to remove.' : ($force ? "Removed {$removed}." : "{$removed} to remove. Nothing changed yet: run again with --force."));

        return self::SUCCESS;
    }
}
