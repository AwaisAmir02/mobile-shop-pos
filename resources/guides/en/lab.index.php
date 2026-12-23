<?php

// Guide: Lab. Labels match the screen exactly.

return [
    'title' => 'Lab',
    'summary' => 'The worklist of ordered tests, and walk-in tests.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'Worklist',
            'items' => [
                ['label' => 'Status', 'text' => 'Ordered, in progress, done or cancelled.'],
                ['label' => 'Walk-in test', 'text' => 'A test with no visit, for a patient who came for the test only.'],
                ['label' => 'Bill', 'text' => 'Bills a walk-in test. Tests ordered at a visit go on the visit\'s bill.'],
            ],
        ],
    ],
];
