<?php

// Guide: Exams. Labels match the screen exactly.

return [
    'title' => 'Exams',
    'summary' => 'Your exams and tests, and the grading scales.',
    'sections' => [
        [
            'id' => 'exams',
            'heading' => 'Exams',
            'intro' => 'Open an exam to add its papers, enter marks and publish results.',
            'items' => [
                [
                    'label' => 'Add Exam',
                    'text' => 'A name and the date it was held.',
                ],
            ],
        ],
        [
            'id' => 'grading',
            'heading' => 'Grading',
            'intro' => 'Grades go by percentage; passing goes by each paper\'s pass mark.',
            'items' => [
                [
                    'label' => 'Add scale',
                    'text' => 'Another scale a class can use instead of the default, chosen under Classes.',
                ],
            ],
        ],
    ],
];
