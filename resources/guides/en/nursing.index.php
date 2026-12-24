<?php

// Guide: Nursing station. Labels match the screen exactly.

return [
    'title' => 'Nursing station',
    'summary' => 'Everyone in a bed now, with the doses due and the vitals to take.',
    'sections' => [
        [
            'id' => 'ward',
            'heading' => 'On the ward',
            'items' => [
                [
                    'label' => 'overdue',
                    'text' => 'Doses due more than an hour ago and not marked.',
                ],
                [
                    'label' => 'due now',
                    'text' => 'Doses due within the hour.',
                ],
                [
                    'label' => 'Vitals',
                    'text' => 'When vitals were last taken: amber past 6 hours on a ward, past an hour in an ICU.',
                ],
                [
                    'label' => 'Refresh',
                    'text' => 'The screen doesn\'t refresh itself, so the idle sign-out still works. Press it to see the latest.',
                ],
            ],
        ],
    ],
];
