<?php

namespace App\Console\Commands;

use App\Actions\Retainers;
use Illuminate\Console\Command;

class BillRetainers extends Command
{
    protected $signature = 'retainers:bill';

    protected $description = 'Bill every retainer month that has reached its bill day and isn\'t billed yet (Company group agencies)';

    public function handle(): int
    {
        $count = Retainers::billDue();

        $this->info("Made {$count} retainer invoice(s).");

        return self::SUCCESS;
    }
}
