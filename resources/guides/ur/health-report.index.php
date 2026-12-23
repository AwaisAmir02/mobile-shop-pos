<?php

// Guide (Roman Urdu): Health Report. Labels match the screen exactly.

return [
    'title' => 'Health Report',
    'summary' => 'Visits aur admissions ki aamdani, bills se, department aur doctor ke hisaab se.',
    'sections' => [
        [
            'id' => 'report',
            'heading' => 'Report',
            'items' => [
                ['label' => 'OPD', 'text' => 'Visits ke bill, doctor ke department ke hisaab se.'],
                ['label' => 'IPD', 'text' => 'Admissions ke bill, admission ke department ke hisaab se.'],
            ],
        ],
    ],
];
