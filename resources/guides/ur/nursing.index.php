<?php

// Guide (Roman Urdu): Nursing station. Labels match the screen exactly.

return [
    'title' => 'Nursing station',
    'summary' => 'Abhi bed par har mareez, deni wali doses aur lene wale vitals ke saath.',
    'sections' => [
        [
            'id' => 'ward',
            'heading' => 'Ward par',
            'items' => [
                [
                    'label' => 'overdue',
                    'text' => 'Ek ghante se zyada pehle ki doses jo likhi nahin gayin.',
                ],
                [
                    'label' => 'due now',
                    'text' => 'Agle ghante ki doses.',
                ],
                [
                    'label' => 'Vitals',
                    'text' => 'Vitals aakhri baar kab liye: ward par 6 ghante, ICU mein ek ghante baad peela.',
                ],
                [
                    'label' => 'Refresh',
                    'text' => 'Screen khud refresh nahin hoti, taake idle sign-out chalta rahe. Taza haal ke liye dabayein.',
                ],
            ],
        ],
    ],
];
