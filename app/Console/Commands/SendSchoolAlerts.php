<?php

namespace App\Console\Commands;

use App\Actions\SchoolAlerts;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Console\Command;

class SendSchoolAlerts extends Command
{
    protected $signature = 'school:alerts {--limit=300}';

    protected $description = 'Send due WhatsApp messages to parents: absences today, new fee vouchers, fee due reminders and published exam results (schools and academies)';

    public function handle(CustomerNotifications $notifications): int
    {
        $sent = SchoolAlerts::sendDue($notifications, (int) $this->option('limit'));

        $this->info("Sent {$sent['absences']} absence alert(s), {$sent['vouchers']} fee voucher(s), {$sent['reminders']} due reminder(s) and {$sent['results']} exam result(s).");

        return self::SUCCESS;
    }
}
