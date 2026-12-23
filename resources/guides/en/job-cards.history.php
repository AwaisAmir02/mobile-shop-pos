<?php

// Guide: Unit History. Labels match the screen exactly.

return [
    'title' => 'Unit History',
    'summary' => 'Every job done on one unit, found by its own number.',
    'sections' => [
        [
            'id' => 'lookup',
            'heading' => 'Finding a unit',
            'intro' => 'Type the serial, chassis or registration number from the unit. Spaces, dashes and capitals don\'t matter.',
            'items' => [
                [
                    'label' => 'Under warranty',
                    'text' => 'Shown at the top when an earlier job on this unit is still under warranty, with that job\'s number.',
                ],
                [
                    'label' => 'History',
                    'text' => 'On a job card, under each unit: how many earlier jobs it has had. Tap it to open this list.',
                ],
            ],
        ],
    ],
];
