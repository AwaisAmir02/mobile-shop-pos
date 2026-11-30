<?php

// Guide (Roman Urdu): Reservations. Labels match the screen exactly.

return [
    'title' => 'Reservations',
    'summary' => 'Din bhar ki table bookings.',
    'sections' => [
        [
            'id' => 'bookings',
            'heading' => 'Bookings',
            'intro' => 'Ek table par do bookings ek waqt nahin ho saktin. Customer messages on hon to kuch ghante pehle WhatsApp reminder jata hai.',
            'items' => [
                [
                    'label' => 'New Booking',
                    'text' => 'Naam, mobile, mehmaan aur waqt. Table khali chhorein to sab se chhoti munasib table mil jati hai.',
                ],
                [
                    'label' => 'Seat',
                    'text' => 'Aa gaye: table ka order khul jata hai.',
                ],
                [
                    'label' => 'No-show',
                    'text' => 'Table khali; deposit liya ho to rakh liya jata hai.',
                ],
                [
                    'label' => 'Remind',
                    'text' => 'Haath se bhejne ke liye WhatsApp reminder kholta hai.',
                ],
            ],
        ],
    ],
];
