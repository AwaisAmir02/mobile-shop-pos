<?php

// Guide (Roman Urdu): Run Sheets. Labels match the screen exactly.

return [
    'title' => 'Run Sheets',
    'summary' => 'Rider ko parcels dein, aur dekhein kaun bahar hai.',
    'sections' => [
        [
            'id' => 'give',
            'heading' => 'Parcels dena',
            'items' => [
                [
                    'label' => 'Scan a parcel',
                    'text' => 'Har label scan karein, ya list mein tick lagayein. City chunein to sirf us ke parcels nazar aate hain.',
                ],
                [
                    'label' => 'Hand Over',
                    'text' => 'Rider chun kar dabayein. Parcels foran un ke phone par aa jate hain. Baad mein aur dein to usi sheet mein lagte hain.',
                ],
                [
                    'label' => 'Going back to shipper',
                    'text' => 'Wapas jane wale parcels bhi isi list mein hain, wohi rider pohancha sakta hai.',
                ],
            ],
        ],
        [
            'id' => 'sheet',
            'heading' => 'Ek sheet',
            'items' => [
                [
                    'label' => 'Delivered',
                    'text' => 'Jis rider ke paas phone nahin: jis ne liya us ka naam likhein. History mein office ka zikar hota hai.',
                ],
                [
                    'label' => 'Not Delivered',
                    'text' => 'Wajah chunein. Ek nakaam koshish gini jati hai.',
                ],
                [
                    'label' => 'Not Tried',
                    'text' => 'Rider baghair koshish wapas laya. Parcel phir office mein hai.',
                ],
                [
                    'label' => 'Close Sheet',
                    'text' => 'Jab har parcel ka jawab aa jaye. Jo deliver nahin huay woh office mein agli baar ke liye tayyar hain.',
                ],
                [
                    'label' => 'Print Sheet',
                    'text' => 'Har stop, lene wala cash, aur signature ki jagah.',
                ],
            ],
        ],
    ],
];
