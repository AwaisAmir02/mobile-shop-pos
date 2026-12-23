<?php

// Guide: Booking Page. Labels match the screen exactly.

return [
    'title' => 'Booking Page',
    'summary' => 'Turn your booking page on and choose when and what customers can book.',
    'sections' => [
        [
            'id' => 'page',
            'heading' => 'Page',
            'intro' => 'Customers open your page, choose a service, a day and a time, and book with their name and mobile number. No account is needed.',
            'items' => [
                [
                    'label' => 'New link',
                    'text' => 'Makes a new address for the page. The old one stops working, so share the new one again.',
                ],
                [
                    'label' => 'Opening hours',
                    'text' => 'Times are only offered inside these hours. Mark a day closed to take no bookings on it.',
                ],
                [
                    'label' => 'Notice needed (minutes)',
                    'text' => 'How soon before a time it can still be booked online.',
                ],
                [
                    'label' => 'Hold a freed place for (minutes)',
                    'text' => 'How long a place freed by a cancellation is kept for the person offered it from the waitlist.',
                ],
            ],
        ],
        [
            'id' => 'services',
            'heading' => 'What can be booked',
            'intro' => 'Only ticked services show on the page.',
            'items' => [
                [
                    'label' => 'Booked as',
                    'text' => 'A service with one place is booked with any free staff member who takes appointments. A class is booked at its own times until its places are full.',
                ],
                [
                    'label' => 'Class times',
                    'text' => 'The class\'s start times for each weekday, e.g. 07:00, 18:30.',
                ],
            ],
        ],
    ],
];
