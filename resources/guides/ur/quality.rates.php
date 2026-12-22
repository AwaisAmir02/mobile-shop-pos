<?php

// Guide (Roman Urdu): Defect Rates. Labels match the screen exactly.

return [
    'title' => 'Defect Rates',
    'summary' => 'Kitna fail hota hai, supplier aur product ke hisaab se, aur har wajah kitni baar aati hai.',
    'sections' => [
        [
            'id' => 'tables',
            'heading' => 'Tables',
            'items' => [
                [
                    'label' => 'By supplier',
                    'text' => 'In tareekhon mein arrival par inspect hua maal, supplier aur product saath, taake miqdar ek unit mein ho: kitna aaya, kitna fail hua aur rate.',
                ],
                [
                    'label' => 'How often each reason came up',
                    'text' => 'Arrival par fail hue lots, aur rejects wale production runs, wajah ke hisaab se.',
                ],
            ],
        ],
    ],
];
