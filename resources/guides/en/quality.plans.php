<?php

// Guide: Inspection Plans. Labels match the screen exactly.

return [
    'title' => 'Inspection Plans',
    'summary' => 'What each product is checked against. Products without checks go into stock as always.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'A plan',
            'items' => [
                [
                    'label' => 'Checked',
                    'text' => 'On arrival: goods wait outside stock until inspected. When made: the checks are answered as the batch goes into stock, on Production and on a work order.',
                ],
                [
                    'label' => 'Pass or fail',
                    'text' => 'A check answered pass or fail.',
                ],
                [
                    'label' => 'Measured, within limits',
                    'text' => 'A measurement, with the lowest and highest it may be. Outside them it counts as failed.',
                ],
                [
                    'label' => 'Save plan',
                    'text' => 'Saves the checks in this order. Inspections already done keep the checks as they were.',
                ],
            ],
        ],
    ],
];
