<?php

// Guide: Dispensary. Labels match the screen exactly.

return [
    'title' => 'Dispensary',
    'summary' => 'Give out signed prescriptions from your own stock, earliest expiry first.',
    'sections' => [
        [
            'id' => 'give',
            'heading' => 'Giving out',
            'items' => [
                ['label' => 'Switch Stock on', 'text' => 'The dispensary uses your stock: switch it on once.'],
                ['label' => 'Give out', 'text' => 'Choose each quantity. An admitted patient\'s medicines go on their running bill.'],
                [
                    'label' => 'Send to ward',
                    'text' => 'Under Ward orders: stock for an admitted patient\'s medicine chart, about a day\'s doses at a time, onto their running bill.',
                    'tool' => 'inpatient_charts',
                ],
            ],
        ],
    ],
];
