<?php

// Guide (Roman Urdu): Exams. Labels match the screen exactly.

return [
    'title' => 'Exams',
    'summary' => 'Aap ke exams aur tests, aur grading scales.',
    'sections' => [
        [
            'id' => 'exams',
            'heading' => 'Exams',
            'intro' => 'Exam kholein, us ke papers dalein, marks likhein aur results publish karein.',
            'items' => [
                [
                    'label' => 'Add Exam',
                    'text' => 'Naam aur tareekh.',
                ],
            ],
        ],
        [
            'id' => 'grading',
            'heading' => 'Grading',
            'intro' => 'Grade percentage se; pass har paper ke pass mark se.',
            'items' => [
                [
                    'label' => 'Add scale',
                    'text' => 'Default ki jagah koi class doosra scale use kar sakti hai, Classes mein chunein.',
                ],
            ],
        ],
    ],
];
