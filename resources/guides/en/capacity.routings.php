<?php

// Guide: Routings. Labels match the screen exactly.

return [
    'title' => 'Routings',
    'summary' => 'The steps each product goes through, at which work centre, and the minutes each takes. Used for load and dates only; costing stays as it is.',
    'sections' => [
        [
            'id' => 'steps',
            'heading' => 'Steps',
            'items' => [
                [
                    'label' => 'Product',
                    'text' => 'Choose the product to give it a routing, or choose one from the list to change it.',
                ],
                [
                    'label' => 'Setup',
                    'text' => 'Minutes once per order before the step starts, like setting up a machine.',
                ],
                [
                    'label' => 'Minutes a unit',
                    'text' => 'Minutes for each unit made at that step.',
                ],
                [
                    'label' => 'Move up',
                    'text' => 'Steps run in order: each starts after the one before.',
                ],
                [
                    'label' => 'Save routing',
                    'text' => 'Saves the steps. Clear every step and save to remove the routing.',
                ],
            ],
        ],
    ],
];
