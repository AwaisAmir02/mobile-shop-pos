<?php

// Guide: Theatre. Labels match the screen exactly.

return [
    'title' => 'Theatre',
    'summary' => 'Each day\'s operation theatre bookings.',
    'sections' => [
        [
            'id' => 'book',
            'heading' => 'Booking',
            'items' => [
                ['label' => 'Book theatre', 'text' => 'Theatre, surgeon, anaesthetist and time. A clash with another booking is refused.'],
                ['label' => 'Package', 'text' => 'A procedure package from your menu, with its price.'],
                ['label' => 'Bill', 'text' => 'Once done, bills it: on the admission, or on the payer\'s account.'],
            ],
        ],
    ],
];
