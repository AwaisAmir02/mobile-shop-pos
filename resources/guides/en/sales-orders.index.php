<?php

// Guide: Orders. Labels match the screen exactly.

return [
    'title' => 'Orders',
    'summary' => 'Orders booked for customers. Their stock is held, so it can\'t be sold twice, until they are delivered and become sales.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'The list',
            'items' => [
                [
                    'label' => 'Book Order',
                    'text' => 'A new order for a customer.',
                ],
                [
                    'label' => 'Load Sheets',
                    'text' => 'Put booked orders on a van for a day\'s run.',
                ],
                [
                    'label' => 'Status',
                    'text' => 'Booked, On a van, Delivered or Cancelled.',
                ],
            ],
        ],
        [
            'id' => 'phone',
            'heading' => 'My Route, on the phone',
            'intro' => 'Order bookers and van salesmen work from My Route on their phone. It shows only the routes they book and the '
                .'vans they take out; the owner sees all of them. No location is recorded.',
            'items' => [
                ['label' => 'Book orders', 'text' => 'The route\'s customers in visiting order. Tap one, add items, tap Book Order: the same order as booking it here, booked by them.'],
                ['label' => 'Deliveries', 'text' => 'The stops on their van. Delivered needs a photo or the customer\'s signature; Not Delivered keeps the order '
                    .'booked for another day. If the connection drops, the page sends it again when it is back.'],
            ],
        ],
    ],
];
