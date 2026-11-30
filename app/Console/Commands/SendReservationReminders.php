<?php

namespace App\Console\Commands;

use App\Actions\ReservationReminders;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Console\Command;

class SendReservationReminders extends Command
{
    protected $signature = 'food:reminders {--limit=200}';

    protected $description = 'Send due WhatsApp reminders for table bookings (food businesses)';

    public function handle(CustomerNotifications $notifications): int
    {
        $this->info('Sent '.ReservationReminders::sendDue($notifications, (int) $this->option('limit')).' table booking reminder(s).');

        return self::SUCCESS;
    }
}
