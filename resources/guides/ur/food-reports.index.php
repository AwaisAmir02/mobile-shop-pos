<?php

// Guide (Roman Urdu): Food Reports. Labels match the screen exactly.

return [
    'title' => 'Food Reports',
    'summary' => 'Kya bika aur kitne ka pada, bills par tax aur tips, ingredients aur voids.',
    'sections' => [
        [
            'id' => 'reports',
            'heading' => 'Kaise parhein',
            'items' => [
                [
                    'label' => 'Food cost',
                    'text' => 'Menu items ki recipe cost un ki sale ke muqable mein, aur jo recipes ne maanga magar stock mein nahin tha.',
                ],
                [
                    'label' => 'Sales tax on bills',
                    'text' => 'Aap ki apni rates par, apni return check karne ke liye total. Kahin file nahin hota.',
                ],
                [
                    'label' => 'Tips by staff',
                    'text' => 'Har shakhs ka kitna banta hai, us ki salary slip par.',
                ],
                [
                    'label' => 'Kitchen voids',
                    'text' => 'Jo kitchen ke paas jane ke baad hataya gaya, aur kyun.',
                ],
            ],
        ],
    ],
];
