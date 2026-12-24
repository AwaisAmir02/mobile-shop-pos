<?php

// Guide: Health Setup. Labels match the screen exactly.

return [
    'title' => 'Health Setup',
    'summary' => 'Doctors, tests, panels, wards and who may see records.',
    'sections' => [
        [
            'id' => 'doctors',
            'heading' => 'Doctors',
            'items' => [
                ['label' => 'Add doctor', 'text' => 'A doctor is a staff member: new, or from your staff.'],
                ['label' => 'Consultation fee', 'text' => 'Put on the bill for each OPD visit with this doctor.'],
                ['label' => 'Doctor\'s share %', 'text' => 'Of their consultations, in Staff Earnings and payroll.'],
            ],
        ],
        [
            'id' => 'tests',
            'heading' => 'Tests',
            'items' => [
                ['label' => 'Add test', 'text' => 'Its price and parameters, each with a unit and a normal range.'],
            ],
        ],
        [
            'id' => 'charges',
            'heading' => 'Charges',
            'items' => [
                ['label' => 'ER consultation fee', 'text' => 'Billed for each ER visit instead of the doctor\'s fee. Blank uses the doctor\'s fee.', 'tool' => 'emergency'],
                ['label' => 'Blood bank processing', 'text' => 'Charged per unit issued. Blank isn\'t billed.', 'tool' => 'blood_bank'],
            ],
        ],
        [
            'id' => 'privacy',
            'heading' => 'Privacy & alerts',
            'owner' => true,
            'items' => [
                ['label' => 'Let me see clinical records', 'text' => 'Your own access as owner. Every change is logged.'],
                ['label' => 'Two-step sign-in', 'text' => 'Everyone with clinical access uses an authenticator app too. Reset someone\'s here.'],
            ],
        ],
    ],
];
