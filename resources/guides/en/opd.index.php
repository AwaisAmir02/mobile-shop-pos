<?php

// Guide: OPD. Labels match the screen exactly.

return [
    'title' => 'OPD',
    'summary' => 'Each doctor\'s day: booked times and walk-in tokens on one board.',
    'sections' => [
        [
            'id' => 'book',
            'heading' => 'Booking',
            'items' => [
                ['label' => 'Book / Token', 'text' => 'Pick the patient and doctor. With a time it is a booking; without one it is the next walk-in token.'],
                ['label' => 'Slip', 'text' => 'Prints the token slip for the patient.'],
                ['label' => 'Link patient', 'text' => 'An online booking has no patient yet: link it to one when they arrive.'],
            ],
        ],
        [
            'id' => 'day',
            'heading' => 'Through the day',
            'items' => [
                ['label' => 'Arrived', 'text' => 'Moves a booking into the waiting queue.'],
                ['label' => 'Bill', 'text' => 'The consultation fee, procedures and tests on one bill, on the payer\'s account.'],
                ['label' => 'No-show', 'text' => 'The patient didn\'t come.'],
            ],
        ],
    ],
];
