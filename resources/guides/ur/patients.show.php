<?php

// Guide (Roman Urdu): A patient's page. Labels match the screen exactly.

return [
    'title' => 'A patient\'s page',
    'summary' => 'Mareez ki tafseel, kaun paise deta hai, visits aur admissions, aur records ke links.',
    'sections' => [
        [
            'id' => 'details',
            'heading' => 'Tafseel',
            'items' => [
                ['label' => 'Edit details', 'text' => 'Naam, jins, tareekh-e-paidaish, phone, CNIC, allergies, bimariyan aur tasveer.'],
                ['label' => 'Who pays from now on', 'text' => 'Naye bill doosre account par. Purane bill wahin rehte hain.'],
                ['label' => 'Book OPD', 'text' => 'Is mareez ki doctor ke saath booking, ya token.'],
            ],
        ],
        [
            'id' => 'records',
            'heading' => 'Clinical records',
            'items' => [
                ['label' => 'Clinical records', 'text' => 'Har visit, nuskha, test aur admission, clinical access walon ke liye. Kholna log hota hai.'],
            ],
        ],
        [
            'id' => 'access-log',
            'heading' => 'Kis ne kya khola',
            'owner' => true,
            'items' => [
                ['label' => 'Access log', 'text' => 'Is mareez ke records ka har view, print, tabdeeli aur online kholna: kaun, kya, kab.'],
            ],
        ],
    ],
];
