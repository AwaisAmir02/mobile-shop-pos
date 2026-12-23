<?php

// Guide (Roman Urdu): Health Setup. Labels match the screen exactly.

return [
    'title' => 'Health Setup',
    'summary' => 'Doctors, tests, panels, wards aur records kaun dekh sakta hai.',
    'sections' => [
        [
            'id' => 'doctors',
            'heading' => 'Doctors',
            'items' => [
                ['label' => 'Add doctor', 'text' => 'Doctor staff ka fard hai: naya, ya staff mein se.'],
                ['label' => 'Consultation fee', 'text' => 'Is doctor ke har OPD visit ke bill par.'],
                ['label' => 'Doctor\'s share %', 'text' => 'Unki consultations ka, Staff Earnings aur payroll mein.'],
            ],
        ],
        [
            'id' => 'tests',
            'heading' => 'Tests',
            'items' => [
                ['label' => 'Add test', 'text' => 'Qeemat aur parameters, har ek ka unit aur normal range.'],
            ],
        ],
        [
            'id' => 'privacy',
            'heading' => 'Privacy aur alerts',
            'owner' => true,
            'items' => [
                ['label' => 'Let me see clinical records', 'text' => 'Owner ke tor par aapka access. Har tabdeeli log hoti hai.'],
                ['label' => 'Two-step sign-in', 'text' => 'Clinical access wale sab authenticator app bhi istemal karte hain. Yahan reset karein.'],
            ],
        ],
    ],
];
