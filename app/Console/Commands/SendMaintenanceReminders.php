<?php

namespace App\Console\Commands;

use App\Actions\MaintenancePlans;
use Illuminate\Console\Command;

/** Emails each factory's owner once about maintenance due now or within a week. */
class SendMaintenanceReminders extends Command
{
    protected $signature = 'maintenance:reminders';

    protected $description = 'Email owners about maintenance due now or soon';

    public function handle(): int
    {
        $this->info('Schedules reminded about: '.MaintenancePlans::remind().'.');

        return self::SUCCESS;
    }
}
