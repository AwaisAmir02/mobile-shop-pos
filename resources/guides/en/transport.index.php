<?php

// Guide: Transport. Labels match the screen exactly.

return [
    'title' => 'Transport',
    'summary' => 'Routes, their monthly fee, and who rides each.',
    'sections' => [
        [
            'id' => 'routes',
            'heading' => 'Routes',
            'intro' => 'A rider is billed the route\'s fee on the family\'s voucher, under Transport.',
            'items' => [
                [
                    'label' => 'Add Route',
                    'text' => 'Name, monthly fee, vehicle, driver and stops.',
                ],
                [
                    'label' => 'Running',
                    'text' => 'Off: no transport fee is billed on that route.',
                ],
            ],
        ],
    ],
];
