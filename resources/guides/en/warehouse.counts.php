<?php

// Guide: Stock Counts. Labels match the screen exactly.

return [
    'title' => 'Stock Counts',
    'summary' => 'Counting what is on the shelves, and setting the records to it.',
    'sections' => [
        [
            'id' => 'start',
            'heading' => 'Start a count',
            'items' => [
                [
                    'label' => 'Everything here',
                    'text' => 'Every product the branch holds or has in a bin, one line a bin and one for No bin.',
                ],
                [
                    'label' => 'Chosen products',
                    'text' => 'Only the ones you add.',
                ],
                [
                    'label' => 'Blind count',
                    'text' => 'Counters see no figures from the records, only the lines to count.',
                ],
            ],
        ],
    ],
];
