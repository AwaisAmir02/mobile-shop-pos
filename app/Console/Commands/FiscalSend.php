<?php

namespace App\Console\Commands;

use App\Actions\FiscalReporting;
use Illuminate\Console\Command;

/** Sends again the tax authority reports that couldn't go when the bill was made (App\Actions\FiscalReporting). */
class FiscalSend extends Command
{
    protected $signature = 'fiscal:send {--limit=50}';

    protected $description = 'Send waiting sales tax invoices to FBR, PRA, SRB or KPRA';

    public function handle(): int
    {
        $sent = FiscalReporting::sendDue((int) $this->option('limit'));
        $this->info($sent.' tried.');

        return self::SUCCESS;
    }
}
