<?php

// Guide: Platform Orders. Labels match the screen exactly.

return [
    'title' => 'Platform Orders',
    'summary' => 'Orders from a delivery app, into the kitchen and billed when picked up.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Orders',
            'items' => [
                [
                    'label' => 'Match',
                    'text' => 'Matches the platform\'s item to your menu item; its next orders match by themselves.',
                ],
                [
                    'label' => 'Accept to kitchen',
                    'text' => 'Sends it to the kitchen at once. Watch the time left.',
                ],
                [
                    'label' => 'Picked up',
                    'text' => 'Bills it as that platform\'s sale.',
                ],
                [
                    'label' => 'Connect',
                    'text' => 'A connection for a delivery app (Channel API). Your own website connects in Settings › Online Store instead.',
                ],
            ],
        ],
    ],
];
