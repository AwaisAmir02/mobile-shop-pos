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
    ],
];
