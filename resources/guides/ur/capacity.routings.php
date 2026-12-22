<?php

// Guide (Roman Urdu): Routings. Labels match the screen exactly.

return [
    'title' => 'Routings',
    'summary' => 'Har product kin steps se guzarta hai, kis work centre par, aur har step kitne minute leta hai. Sirf load aur tareekhon ke liye; costing waisi hi rehti hai.',
    'sections' => [
        [
            'id' => 'steps',
            'heading' => 'Steps',
            'items' => [
                [
                    'label' => 'Product',
                    'text' => 'Routing dene ke liye product chunein, ya badalne ke liye list se ek chunein.',
                ],
                [
                    'label' => 'Setup',
                    'text' => 'Step shuru hone se pehle har order par ek baar ke minute, jaise machine set karna.',
                ],
                [
                    'label' => 'Minutes a unit',
                    'text' => 'Us step par har unit banane ke minute.',
                ],
                [
                    'label' => 'Move up',
                    'text' => 'Steps tarteeb se chalte hain: har ek pichhle ke baad shuru hota hai.',
                ],
                [
                    'label' => 'Save routing',
                    'text' => 'Steps save karta hai. Sab steps khali karke save karein to routing hat jati hai.',
                ],
            ],
        ],
    ],
];
