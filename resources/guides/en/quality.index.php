<?php

// Guide: Quality. Labels match the screen exactly.

return [
    'title' => 'Quality',
    'summary' => 'Goods waiting to be inspected, rejected goods waiting to go back, and every inspection.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'The list',
            'items' => [
                [
                    'label' => 'Waiting',
                    'text' => 'Goods that arrived for a product with checks on arrival. They are not in stock and not owed to the supplier until they are inspected.',
                ],
                [
                    'label' => 'To return',
                    'text' => 'Goods that failed on arrival and still have to go back to the supplier.',
                ],
                [
                    'label' => 'Done',
                    'text' => 'Inspections posted, on arrival and when made, with how much passed and failed.',
                ],
            ],
        ],
    ],
];
