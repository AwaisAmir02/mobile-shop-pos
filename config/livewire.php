<?php

/** Only what differs from Livewire's own config; a key given here replaces Livewire's whole one. */
return [
    'temporary_file_upload' => [
        'disk' => null,
        // Livewire's own cap is 12 MB; a deliverable can be 25 (config/deliverables.php).
        // Every screen still checks its own files against its own, lower, limit.
        'rules' => ['required', 'file', 'max:25600'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => ['png', 'gif', 'bmp', 'svg', 'wav', 'mp4', 'mov', 'avi', 'wmv', 'mp3', 'm4a', 'jpg', 'jpeg', 'mpga', 'webp', 'wma'],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],
];
