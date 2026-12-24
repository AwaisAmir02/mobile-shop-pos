<?php

// Guide: Tiffin Plans (home kitchen) / Standing Orders (bakery). Labels match the screen exactly.

return [
    'title' => 'Tiffin Plans & Standing Orders',
    'summary' => 'The same delivery to a customer on set days, billed by itself each day, week or month.',
    'sections' => [
        [
            'id' => 'day',
            'heading' => 'Deliveries',
            'intro' => 'One day at a time: who gets what, and everything to make in all. A day not skipped counts as delivered.',
            'items' => [
                [
                    'label' => 'To make',
                    'text' => 'Every line going out that day added up, skips left out: the kitchen\'s or bakery\'s list.',
                ],
                [
                    'label' => 'Skip',
                    'text' => 'Nothing goes out that day. Deliver puts it back.',
                ],
                [
                    'label' => 'Skip days…',
                    'text' => 'A run of days off, like a trip out of town. Days already on a bill for what was delivered can\'t be skipped.',
                ],
            ],
        ],
        [
            'id' => 'plans',
            'heading' => 'Plans',
            'items' => [
                [
                    'label' => 'New plan',
                    'text' => 'The customer, the days it delivers and what it delivers. A line can be an item from your menu or products, or your own words like "Lunch, chef\'s choice". Give a line a day to send it that day only.',
                ],
                [
                    'label' => 'Priced',
                    'text' => 'For what is delivered: billed the day after each period ends, for the days delivered. A fixed price: billed when the period starts, in part for a part period, and skips don\'t change it.',
                ],
                [
                    'label' => 'Bill now',
                    'text' => 'Bills the oldest period due straight away instead of waiting for the night\'s run. Each bill goes unpaid on the customer\'s account.',
                ],
                [
                    'label' => 'Bill again',
                    'text' => 'After a period\'s bill was cancelled, bills it once more. A cancelled bill is never billed again by itself.',
                ],
                [
                    'label' => 'End',
                    'text' => 'Stops it after today. A period already delivered is still billed.',
                ],
            ],
        ],
    ],
];
