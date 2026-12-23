<?php

// Guide: Online Booking. Labels match the screen exactly.

return [
    'title' => 'Online Booking',
    'summary' => 'Customers book themselves on your page, and wait for a full time.',
    'sections' => [
        [
            'id' => 'waitlist',
            'heading' => 'The waitlist',
            'intro' => 'A customer who wants a full time joins its waitlist from your booking page. When a booking for that time is cancelled or moved, the first person waiting is offered the place.',
            'items' => [
                [
                    'label' => 'Offered until',
                    'text' => 'The place is held for them until this time. They book it from the link in their WhatsApp message; if they don\'t, it goes to the next person.',
                ],
                [
                    'label' => 'Send on WhatsApp',
                    'text' => 'Opens WhatsApp with the offer written out, for when the message couldn\'t be sent by itself (shown in red).',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Takes them off the waitlist. A place they were holding goes to the next person.',
                ],
            ],
        ],
        [
            'id' => 'booked',
            'heading' => 'Booked online',
            'intro' => 'Coming bookings customers made themselves. They are ordinary appointments, marked "Booked online" on the calendar.',
            'items' => [],
        ],
    ],
];
