<?php

// Guide (Roman Urdu): Online Booking. Labels match the screen exactly.

return [
    'title' => 'Online Booking',
    'summary' => 'Customer aap ke page par khud booking karte hain, aur bhare hue time ka intezar.',
    'sections' => [
        [
            'id' => 'waitlist',
            'heading' => 'Waitlist',
            'intro' => 'Jo customer bhara hua time chahta hai woh booking page se us ki waitlist mein shamil hota hai. Jab us time ki koi booking cancel ya move ho, to pehle intezar karne wale ko jagah offer hoti hai.',
            'items' => [
                [
                    'label' => 'Offered until',
                    'text' => 'Jagah is waqt tak un ke liye rakhi jati hai. Woh WhatsApp message ke link se book karte hain; warna yeh agle shakhs ko chali jati hai.',
                ],
                [
                    'label' => 'Send on WhatsApp',
                    'text' => 'Offer likha hua WhatsApp mein kholta hai, jab message khud na ja saka ho (laal mein dikhta hai).',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Waitlist se hata deta hai. Jo jagah un ke liye rakhi thi woh agle shakhs ko chali jati hai.',
                ],
            ],
        ],
        [
            'id' => 'booked',
            'heading' => 'Booked online',
            'intro' => 'Aane wali bookings jo customers ne khud ki. Yeh aam appointments hain, calendar par "Booked online" ke nishan ke saath.',
            'items' => [],
        ],
    ],
];
