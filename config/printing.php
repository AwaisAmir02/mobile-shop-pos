<?php

return [
    // Where shops download the signed Windows print agent (agent/windows). Empty: the Printers
    // screen explains how to get it from support instead. Never served from public/.
    'agent_download_url' => env('PRINT_AGENT_DOWNLOAD_URL'),
];
