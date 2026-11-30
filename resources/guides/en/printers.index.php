<?php

// Guide: Printers. Labels match the screen exactly.

return [
    'title' => 'Printers',
    'summary' => 'Tickets and bills straight to your thermal printers through the print agent.',
    'sections' => [
        [
            'id' => 'printers',
            'heading' => 'Setting up',
            'intro' => 'Browser printing keeps working whatever happens here.',
            'items' => [
                [
                    'label' => 'Add agent',
                    'text' => 'Makes a token, shown once, for the print agent on your computer.',
                ],
                [
                    'label' => 'Add Printer',
                    'text' => 'A network printer by its IP address, or one installed in Windows by its name, and the station it prints for.',
                ],
                [
                    'label' => 'Test',
                    'text' => 'Prints a test page.',
                ],
                [
                    'label' => 'Retry',
                    'text' => 'Tries a failed print again.',
                ],
            ],
        ],
    ],
];
