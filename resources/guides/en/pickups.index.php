<?php

// Guide: Pickups. Labels match the screen exactly.

return [
    'title' => 'Pickups',
    'summary' => 'Shippers to collect from, and who goes.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'Planning',
            'items' => [
                [
                    'label' => 'Add Pickup',
                    'text' => 'Choose the shipper and the day. Their usual pickup address fills itself in from their Courier Terms.',
                ],
                [
                    'label' => 'Rider',
                    'text' => 'The pickup shows on their phone that day. Leave it on Decide later if you don\'t know yet.',
                ],
                [
                    'label' => 'Collected',
                    'text' => 'Untick any booked parcel you did not get, and enter how many you took. Parcels not booked yet are booked at the office.',
                ],
            ],
        ],
        [
            'id' => 'reverse',
            'heading' => 'Returns from buyers',
            'items' => [
                [
                    'label' => 'Reverse Pickup',
                    'text' => 'A buyer sends something back to a shipper. Enter where to collect it and where it goes: it is booked as a parcel to the shipper, charged on their rate card, with a pickup at the buyer\'s door. No cash is collected on it.',
                    'needs' => 'parcels',
                ],
                [
                    'label' => 'Reverse',
                    'text' => 'Marks a pickup that is one buyer\'s return. Collected takes only that parcel. Cancelling the parcel cancels its pickup too.',
                ],
            ],
        ],
    ],
];
