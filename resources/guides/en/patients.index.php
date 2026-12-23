<?php

// Guide: Patients. Labels match the screen exactly.

return [
    'title' => 'Patients',
    'summary' => 'Register a patient once and find them again by MR number, name, phone or CNIC. Each patient has a payer: the account their bills go on.',
    'sections' => [
        [
            'id' => 'register',
            'heading' => 'Registering',
            'items' => [
                ['label' => 'Register Patient', 'text' => 'Opens the form. The patient gets the next MR number.'],
                ['label' => 'Who pays', 'text' => 'The patient themselves, a family member or employer already on file, or someone new.'],
                ['label' => 'The patient is the payer\'s', 'text' => 'Their relation, such as Son or Wife. A child is usually on a parent\'s account.'],
                ['label' => 'Patient\'s own mobile', 'text' => 'An adult\'s own number. Their online code goes here, never to the payer.'],
                ['label' => 'Allergies', 'text' => 'Shown in red at the top of every visit. Kept encrypted.'],
            ],
        ],
        [
            'id' => 'find',
            'heading' => 'Finding',
            'items' => [
                ['label' => 'Search patients', 'text' => 'MR number, name, phone or the full CNIC.'],
            ],
        ],
    ],
];
