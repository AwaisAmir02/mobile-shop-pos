<?php

namespace App\Console\Commands;

use App\Actions\Deliverables;
use Illuminate\Console\Command;

/** Warns about, then removes, the files of projects closed a year ago. */
class CleanDeliverables extends Command
{
    protected $signature = 'deliverables:clean';

    protected $description = 'Warn owners about, then remove, files on projects closed 12 months ago';

    public function handle(): int
    {
        $warned = Deliverables::warnAboutOldFiles();
        $removed = Deliverables::removeOldFiles();

        $this->info("Projects warned about: {$warned}. Files removed: {$removed}.");

        return self::SUCCESS;
    }
}
