<?php

// Guide: Warehouse. Labels match the screen exactly.

return [
    'title' => 'Warehouse',
    'summary' => 'The bins of the branch you are working in. Bins only say where stock sits; stock not put in one is under No bin.',
    'sections' => [
        [
            'id' => 'bins',
            'heading' => 'Bins',
            'items' => [
                [
                    'label' => 'New Bin',
                    'text' => 'Add a rack, shelf or bin by its code, like A-01, and a name if it helps.',
                ],
                [
                    'label' => 'Products',
                    'text' => 'How many products are in the bin. Open it to see them, put stock away or move it.',
                ],
                [
                    'label' => 'Archive',
                    'text' => 'Only an empty bin. Its history stays.',
                ],
            ],
        ],
        [
            'id' => 'order',
            'heading' => 'The order stock leaves',
            'items' => [
                [
                    'label' => 'No bin',
                    'text' => 'Stock that is in no bin goes first, then bins in code order. Pick lists on work orders and orders show the same order.',
                ],
            ],
        ],
    ],
];
