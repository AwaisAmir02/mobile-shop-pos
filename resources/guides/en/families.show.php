<?php

// Guide: Family. Labels match the screen exactly.

return [
    'title' => 'Family',
    'summary' => 'One family: the children, every fee voucher, what they owe, and collecting fees.',
    'sections' => [
        [
            'id' => 'collect',
            'heading' => 'Collecting fees',
            'intro' => 'One receipt for any amount.',
            'items' => [
                [
                    'label' => 'Collect Fee',
                    'text' => 'Pays the oldest voucher first; anything more is kept as an advance.',
                ],
                [
                    'label' => 'Waiting for the next voucher',
                    'text' => 'A charge, fine or concession that goes on the next voucher.',
                ],
                [
                    'label' => 'Parent link',
                    'text' => 'Fees for whoever has it; attendance only with a code sent to the family\'s mobile.',
                ],
            ],
        ],
    ],
];
