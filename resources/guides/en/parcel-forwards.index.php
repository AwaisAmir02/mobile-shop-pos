<?php

// Guide: Partner Couriers. Labels match the screen exactly.

return [
    'title' => 'Partner Couriers',
    'summary' => 'Hand parcels for cities you do not reach to Leopards or PostEx.',
    'sections' => [
        [
            'id' => 'send',
            'heading' => 'To Send',
            'items' => [
                [
                    'label' => 'Choose Courier',
                    'text' => 'Pick who delivers in that city and find it on their list. You are asked once per city.',
                ],
                [
                    'label' => 'Send with Partner',
                    'text' => 'Tick the parcels and press it. Each one is booked on your own account with them, with the same COD.',
                ],
                [
                    'label' => 'Tracking number',
                    'text' => 'Type a number to send any other parcel, even for a city your riders cover.',
                ],
            ],
        ],
        [
            'id' => 'with',
            'heading' => 'With Them',
            'items' => [
                [
                    'label' => 'Label',
                    'text' => 'Print their label and stick it on the parcel.',
                ],
                [
                    'label' => 'Check',
                    'text' => 'Asks them now. It is also checked by itself through the day, and a delivered parcel closes on its own.',
                ],
                [
                    'label' => 'Received Back',
                    'text' => 'Press it when a returned parcel is in your hands. Then try again or send it back to the shipper.',
                ],
                [
                    'label' => 'Delivered',
                    'text' => 'Only if you know it was delivered and their status is stuck.',
                ],
            ],
        ],
    ],
];
