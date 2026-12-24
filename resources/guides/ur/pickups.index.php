<?php

// Guide (Roman Urdu): Pickups. Labels match the screen exactly.

return [
    'title' => 'Pickups',
    'summary' => 'Kis shipper se lena hai, aur kaun jaye ga.',
    'sections' => [
        [
            'id' => 'plan',
            'heading' => 'Plan karna',
            'items' => [
                [
                    'label' => 'Add Pickup',
                    'text' => 'Shipper aur din chunein. Un ka pickup address Courier Terms se khud aa jata hai.',
                ],
                [
                    'label' => 'Rider',
                    'text' => 'Us din un ke phone par nazar aata hai. Abhi maloom nahin to Decide later rehne dein.',
                ],
                [
                    'label' => 'Collected',
                    'text' => 'Jo parcel nahin mila us ka tick hatayein, aur kitne liye woh likhein. Jo book nahin thay woh office mein book karein.',
                ],
            ],
        ],
        [
            'id' => 'reverse',
            'heading' => 'Buyer ki wapsi',
            'items' => [
                [
                    'label' => 'Reverse Pickup',
                    'text' => 'Buyer koi cheez shipper ko wapas bhejta hai. Kahan se lena hai aur kahan dena hai likhein: shipper ke naam parcel book hota hai, un ke rate card par charge, aur buyer ke darwaze par pickup. Is par koi cash nahin liya jata.',
                    'needs' => 'parcels',
                ],
                [
                    'label' => 'Reverse',
                    'text' => 'Yeh pickup ek buyer ki wapsi hai. Collected sirf wohi parcel leta hai. Parcel cancel karein to pickup bhi cancel ho jata hai.',
                ],
            ],
        ],
    ],
];
