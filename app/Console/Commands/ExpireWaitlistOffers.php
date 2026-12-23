<?php

namespace App\Console\Commands;

use App\Actions\Waitlist;
use Illuminate\Console\Command;

/** Passes each waitlist offer that ran out to the next person waiting, and closes entries for times already started. */
class ExpireWaitlistOffers extends Command
{
    protected $signature = 'bookings:waitlist';

    protected $description = 'Pass expired waitlist offers on to the next person waiting';

    public function handle(): int
    {
        $result = Waitlist::expireDue();
        $this->info("Expired {$result['expired']}, offered {$result['offered']}.");

        return self::SUCCESS;
    }
}
