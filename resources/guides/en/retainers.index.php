<?php

// Guide: Retainers. Labels match the screen exactly.

return [
    'title' => 'Retainers',
    'summary' => 'A fixed amount billed to a client every month, by itself.',
    'sections' => [
        [
            'id' => 'retainers',
            'heading' => 'Retainers',
            'items' => [
                [
                    'label' => 'New Retainer',
                    'text' => 'The client, what it is for, the monthly amount and the day it bills. Each month\'s invoice is made on that day, unpaid, with your sales tax.',
                ],
                [
                    'label' => 'Bill now',
                    'text' => 'Bills a month that is due now, instead of waiting for the daily run.',
                ],
                [
                    'label' => 'Bill again',
                    'text' => 'After a month\'s invoice was cancelled, bills that month again. A cancelled month is never billed again by itself.',
                ],
                [
                    'label' => 'Pause',
                    'text' => 'Stops billing until you resume. End stops it for good.',
                ],
            ],
        ],
    ],
];
