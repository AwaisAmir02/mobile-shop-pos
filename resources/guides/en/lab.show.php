<?php

// Guide: Test. Labels match the screen exactly.

return [
    'title' => 'Test',
    'summary' => 'One test\'s results, report and signature.',
    'sections' => [
        [
            'id' => 'results',
            'heading' => 'Results',
            'items' => [
                ['label' => 'Start', 'text' => 'The sample is in; the test is in progress.'],
                ['label' => 'Save', 'text' => 'Keeps the values. Each is flagged against its range.'],
                ['label' => 'Attach', 'text' => 'An outside lab\'s report or a scan, kept privately.'],
                ['label' => 'Report & sign', 'text' => 'Signs the report. It can then be printed and opened on the patient\'s link.'],
            ],
        ],
        [
            'id' => 'fix',
            'heading' => 'Corrections',
            'items' => [
                ['label' => 'Amend', 'text' => 'A corrected value with its reason, beside the original.'],
            ],
        ],
    ],
];
