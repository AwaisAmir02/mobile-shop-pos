<?php

// Guide: Cake Orders. Labels match the screen exactly.

return [
    'title' => 'Cake Orders',
    'summary' => 'Cakes ordered ahead: size, flavour, message, pickup time, price and the advance.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Cake orders',
            'items' => [
                [
                    'label' => 'Book a Cake',
                    'text' => 'The advance is kept as the customer\'s deposit until they collect.',
                ],
                [
                    'label' => 'Ready',
                    'text' => 'Made and waiting for pickup.',
                ],
                [
                    'label' => 'Collect',
                    'text' => 'Bills it. The advance pays its part and the rest is paid now or goes on their account.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'The advance stays with the customer as a deposit, to refund from their page.',
                ],
            ],
        ],
    ],
];
