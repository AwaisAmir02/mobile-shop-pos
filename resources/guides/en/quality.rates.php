<?php

// Guide: Defect Rates. Labels match the screen exactly.

return [
    'title' => 'Defect Rates',
    'summary' => 'How much fails, by supplier and product, and how often each reason comes up.',
    'sections' => [
        [
            'id' => 'tables',
            'heading' => 'The tables',
            'items' => [
                [
                    'label' => 'By supplier',
                    'text' => 'Goods inspected on arrival in these dates, supplier and product together so the quantities share a unit: how much arrived, how much failed and the rate.',
                ],
                [
                    'label' => 'How often each reason came up',
                    'text' => 'Lots that failed on arrival, and production runs with rejects, by reason.',
                ],
            ],
        ],
    ],
];
