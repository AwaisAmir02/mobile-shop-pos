<?php

// Guide (Roman Urdu): Library: Books. Labels match the screen exactly.

return [
    'title' => 'Library: Books',
    'summary' => 'Aap ka catalogue: har kitab, us ki copies aur un ke numbers.',
    'sections' => [
        [
            'id' => 'books',
            'heading' => 'Kitabein aur copies',
            'items' => [
                [
                    'label' => 'Add Book',
                    'text' => 'Title, author waghera, aur kitni copies. Har copy ko agla number milta hai; woh kitab mein likh dein.',
                ],
                [
                    'label' => 'Copies',
                    'text' => 'Har copy aur woh shelf par hai, bahar hai ya gum. Yahan copies barhayein.',
                ],
                [
                    'label' => 'Withdraw',
                    'text' => 'Purani ya de di gayi copy. Us ke purane record rehte hain.',
                ],
                [
                    'label' => 'Remove',
                    'text' => 'Jo kitab kabhi na di gayi ho woh delete. Jo di gayi ho woh hata di jati hai, record rehta hai.',
                ],
            ],
        ],
    ],
];
