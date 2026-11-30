<?php

// Guide (Roman Urdu): Cake Orders. Labels match the screen exactly.

return [
    'title' => 'Cake Orders',
    'summary' => 'Pehle se order hue cakes: size, flavour, message, pickup ka waqt, qeemat aur advance.',
    'sections' => [
        [
            'id' => 'orders',
            'heading' => 'Cake orders',
            'items' => [
                [
                    'label' => 'Book a Cake',
                    'text' => 'Advance customer ke deposit ke taur par rehta hai jab tak woh le na jayein.',
                ],
                [
                    'label' => 'Ready',
                    'text' => 'Ban gaya, pickup ka intezar.',
                ],
                [
                    'label' => 'Collect',
                    'text' => 'Bill banata hai. Advance apna hissa ada karta hai, baqi abhi ya khaate mein.',
                ],
                [
                    'label' => 'Cancel',
                    'text' => 'Advance customer ke deposit mein rehta hai, un ke page se wapas karein.',
                ],
            ],
        ],
    ],
];
