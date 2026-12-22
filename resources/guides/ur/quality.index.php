<?php

// Guide (Roman Urdu): Quality. Labels match the screen exactly.

return [
    'title' => 'Quality',
    'summary' => 'Woh maal jo inspection ka intezar kar raha hai, fail hua maal jo wapas jana hai, aur har inspection.',
    'sections' => [
        [
            'id' => 'list',
            'heading' => 'List',
            'items' => [
                [
                    'label' => 'Waiting',
                    'text' => 'Aisa maal jo aa gaya hai aur us product ke arrival checks hain. Inspection tak yeh stock mein nahi aur supplier ka udhaar bhi nahi.',
                ],
                [
                    'label' => 'To return',
                    'text' => 'Arrival par fail hua maal jo abhi supplier ko wapas bhejna hai.',
                ],
                [
                    'label' => 'Done',
                    'text' => 'Post ki hui inspections, arrival aur banane dono par, kitna pass aur kitna fail hua.',
                ],
            ],
        ],
    ],
];
