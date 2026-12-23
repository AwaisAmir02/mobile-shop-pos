<?php

namespace App\Console\Commands;

use App\Actions\HealthAlerts;
use Illuminate\Console\Command;

class SendHealthAlerts extends Command
{
    protected $signature = 'health:alerts {--limit=200}';

    protected $description = 'Send due WhatsApp messages to patients: appointment reminders and "your report is ready" (clinics and hospitals)';

    public function handle(): int
    {
        $sent = HealthAlerts::sendDue((int) $this->option('limit'));

        $this->info("Sent {$sent['reminders']} appointment reminder(s) and {$sent['ready']} record-ready message(s).");

        return self::SUCCESS;
    }
}
