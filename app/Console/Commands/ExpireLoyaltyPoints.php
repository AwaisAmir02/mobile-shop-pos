<?php

namespace App\Console\Commands;

use App\Actions\LoyaltyPoints;
use Illuminate\Console\Command;

class ExpireLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:expire';

    protected $description = 'Write off loyalty points left after their expiry date (only shops that set one)';

    public function handle(): int
    {
        $count = LoyaltyPoints::expireDue();

        $this->info("Wrote off loyalty points on {$count} sale(s).");

        return self::SUCCESS;
    }
}
