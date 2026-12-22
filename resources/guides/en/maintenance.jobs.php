<?php

// Guide: Maintenance Jobs. Labels match the screen exactly.

return [
    'title' => 'Maintenance Jobs',
    'summary' => 'Work done on your machines, planned and breakdowns, with the days each was down and its parts.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'The list',
            'items' => [
                [
                    'label' => 'Down',
                    'text' => 'Whole days the machine could not run, from Down from to Back on; an open job with no end counts to today.',
                ],
                [
                    'label' => 'Parts',
                    'text' => 'Spare parts taken from stock for the job, at cost.',
                ],
            ],
        ],
    ],
];
