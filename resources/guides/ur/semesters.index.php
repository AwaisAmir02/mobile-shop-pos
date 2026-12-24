<?php

// Guide (Roman Urdu): Semesters. Labels match the screen exactly.

return [
    'title' => 'Semesters',
    'summary' => 'Aap ke semesters, aur woh grade points jin se semester courses ka grade banta hai.',
    'sections' => [
        [
            'id' => 'semesters',
            'heading' => 'Semesters',
            'intro' => 'Pehle Classes mein class ko semesters par set karein aur courses ko credit hours dein. Semester khol kar courses register karein, marks likhein, results publish karein aur fees ka voucher banayein.',
            'items' => [
                [
                    'label' => 'Add Semester',
                    'text' => 'Naam (Fall 2026) aur tareekhein. Semesters wali har class isi ko use karti hai.',
                ],
            ],
        ],
        [
            'id' => 'grade-points',
            'heading' => 'Grade points',
            'intro' => '100 mein se marks se grade aur 4 mein se points bante hain. Annual classes apne grading scales hi rakhti hain.',
            'items' => [
                [
                    'label' => 'Edit',
                    'text' => 'Har grade kahan se shuru ho aur us ke points badlein. 0 points wala grade fail hai. Published semester apne grades rakhta hai.',
                ],
            ],
        ],
    ],
];
