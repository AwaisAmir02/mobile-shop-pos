<?php

// Guide: Reservations. Labels match the screen exactly.

return [
    'title' => 'Reservations',
    'summary' => 'Table bookings for the day.',
    'sections' => [
        [
            'id' => 'bookings',
            'heading' => 'Bookings',
            'intro' => 'Two bookings never overlap on one table. A WhatsApp reminder goes a few hours before when customer messages are on.',
            'items' => [
                [
                    'label' => 'New Booking',
                    'text' => 'Name, mobile, guests and time. Leave the table blank for the smallest free one that fits.',
                ],
                [
                    'label' => 'Seat',
                    'text' => 'They have come: opens the table\'s order.',
                ],
                [
                    'label' => 'No-show',
                    'text' => 'Frees the table; a deposit, if taken, is kept.',
                ],
                [
                    'label' => 'Remind',
                    'text' => 'Opens a WhatsApp reminder to send by hand.',
                ],
            ],
        ],
    ],
];
