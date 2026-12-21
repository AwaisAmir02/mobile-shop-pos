<?php

// Guide: Riders. Labels match the screen exactly.

return [
    'title' => 'Riders',
    'summary' => 'Who carries your parcels, and how they sign in.',
    'sections' => [
        [
            'id' => 'add',
            'heading' => 'Adding a rider',
            'items' => [
                [
                    'label' => 'Add Rider',
                    'text' => 'Someone new, or someone already on your staff. If you deliver yourself, add yourself too.',
                ],
                [
                    'label' => 'Signing in',
                    'text' => 'Their own login opens only their parcels and does not count towards your plan\'s staff users. Or use a login someone already has here, or none.',
                ],
                [
                    'label' => 'Working for you now',
                    'text' => 'Untick it when they leave. Their login stops, their history stays.',
                ],
            ],
        ],
        [
            'id' => 'phone',
            'heading' => 'On the rider\'s phone',
            'items' => [
                [
                    'label' => 'To deliver',
                    'text' => 'Each parcel with its address, phone, map and the cash to collect.',
                ],
                [
                    'label' => 'Delivered',
                    'text' => 'They type who took it and take a photo. If the shipper asks for a code, the receiver reads it to them.',
                ],
                [
                    'label' => 'Not Delivered',
                    'text' => 'They choose why. Try Again puts it back on their list the same day.',
                ],
                [
                    'label' => 'No connection',
                    'text' => 'The step waits on the page and is sent by itself once they are back online. They keep the page open.',
                ],
            ],
        ],
    ],
];
