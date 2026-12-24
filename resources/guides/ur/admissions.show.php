<?php

// Guide (Roman Urdu): Admission. Labels match the screen exactly.

return [
    'title' => 'Admission',
    'summary' => 'Hospital mein ek qayam: bed, charges, advance aur discharge.',
    'sections' => [
        [
            'id' => 'bill',
            'heading' => 'Running bill',
            'items' => [
                ['label' => 'Add charge', 'text' => 'Menu se service ya koi bhi raqam, admission par.'],
                ['label' => 'More advance', 'text' => 'Aur deposit leta hai.'],
                ['label' => 'Move bed', 'text' => 'Mareez ko muntaqil karta hai. Har qayam apni rate par.'],
            ],
        ],
        [
            'id' => 'discharge',
            'heading' => 'Discharge',
            'items' => [
                ['label' => 'Discharge', 'text' => 'Kamre ke din jorta hai, advance kaat-ta hai aur baqi payer ke account par.'],
                ['label' => 'Sign', 'text' => 'Discharge summary sign, print ke liye tayyar.'],
            ],
        ],
        [
            'id' => 'chart',
            'heading' => 'Ward par',
            'tool' => 'inpatient_charts',
            'needs' => 'health-clinical',
            'items' => [
                ['label' => 'Chart', 'text' => 'Is qayam ke dawa ke order aur di gayi doses, vitals aur notes.'],
            ],
        ],
    ],
];
