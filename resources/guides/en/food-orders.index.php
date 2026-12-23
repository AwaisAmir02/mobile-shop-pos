<?php

// Guide: Food Orders. Labels match the screen exactly.

return [
    'title' => 'Food Orders',
    'summary' => 'Your tables and the open takeaway and delivery orders, with a token number each.',
    'sections' => [
        [
            'id' => 'floor',
            'heading' => 'Tables',
            'intro' => 'A taken table shows its order number, what it comes to and who took it. Tap a free table to start an order there.',
            'items' => [
                [
                    'label' => 'Floor',
                    'text' => 'Once tables are placed on the floor plan (Food Setup, Arrange floor), they show where they stand. The page refreshes itself.',
                ],
                [
                    'label' => 'List',
                    'text' => 'The plain grid of tables.',
                ],
            ],
        ],
        [
            'id' => 'new',
            'heading' => 'Starting an order',
            'items' => [
                [
                    'label' => 'New Dine-in',
                    'text' => 'Pick the table and, if you like, how many guests.',
                ],
                [
                    'label' => 'New Takeaway',
                    'text' => 'For the counter: the order gets the next token number for today.',
                ],
                [
                    'label' => 'New Delivery',
                    'text' => 'Add the customer\'s phone and address on the order before you bill it.',
                ],
                [
                    'label' => 'Taken by',
                    'text' => 'The waiter or staff member. Tips on the bill go to them.',
                ],
            ],
        ],
    ],
];
