<?php

/** Files agencies hand over to their clients (App\Actions\Deliverables). */
return [
    // Its own disk (config/filesystems.php), outside the folders the nightly backup copies.
    'disk' => env('DELIVERABLES_DISK', 'deliverables'),
    // The server's upload_max_filesize and post_max_size must allow this too, and so must config/livewire.php.
    'max_mb' => 25,
    // How long files are kept once their project is completed or cancelled, and how long before that the owner is told.
    'keep_months' => 12,
    'warn_days' => 30,
];
