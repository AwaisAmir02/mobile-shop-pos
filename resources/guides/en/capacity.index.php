<?php

// Guide: Capacity. Labels match the screen exactly.

return [
    'title' => 'Capacity',
    'summary' => 'Planned work against what each machine or line can do, day by day. It shows overloads; it never moves an order.',
    'sections' => [
        [
            'id' => 'board',
            'heading' => 'The board',
            'items' => [
                [
                    'label' => 'Work centre',
                    'text' => 'Each machine or line, with the hours planned for it and the hours it can work, for two weeks.',
                ],
                [
                    'label' => 'Hours planned / hours it can work',
                    'text' => 'An order\'s hours are spread over its planned dates, step by step at the centre where each is done. Red means more is planned than it can do that day; move an order\'s dates or add hours.',
                ],
                [
                    'label' => 'Shut',
                    'text' => 'A non-working day, a holiday or a machine marked as shut on Work Centres.',
                ],
                [
                    'label' => 'Week before',
                    'text' => 'Week before and Week after move the board a week; Today brings it back.',
                ],
            ],
        ],
        [
            'id' => 'waiting',
            'heading' => 'Orders without dates',
            'items' => [
                [
                    'label' => 'Waiting for dates',
                    'text' => 'Open work orders with a routing but no planned dates. They are not on the board until they have dates; open one and use Earliest dates.',
                ],
            ],
        ],
    ],
];
