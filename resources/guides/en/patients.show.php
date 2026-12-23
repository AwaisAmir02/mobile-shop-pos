<?php

// Guide: A patient's page. Labels match the screen exactly.

return [
    'title' => 'A patient\'s page',
    'summary' => 'Their details, who pays, their visits and admissions, and links to their records.',
    'sections' => [
        [
            'id' => 'details',
            'heading' => 'Details',
            'items' => [
                ['label' => 'Edit details', 'text' => 'Name, sex, date of birth, phone, CNIC, allergies, conditions and photo.'],
                ['label' => 'Who pays from now on', 'text' => 'Moves new bills to another account. Old bills stay where they are.'],
                ['label' => 'Book OPD', 'text' => 'Books this patient with a doctor, or gives a token.'],
            ],
        ],
        [
            'id' => 'records',
            'heading' => 'Clinical records',
            'items' => [
                ['label' => 'Clinical records', 'text' => 'Every visit, prescription, test and admission, for staff with clinical access. Opening it is logged.'],
            ],
        ],
        [
            'id' => 'access-log',
            'heading' => 'Who opened what',
            'owner' => true,
            'items' => [
                ['label' => 'Access log', 'text' => 'Every view, print, change and online opening of this patient\'s records: who, what and when.'],
            ],
        ],
    ],
];
