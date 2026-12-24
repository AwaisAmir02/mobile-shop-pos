<?php

// Guide: Semesters. Labels match the screen exactly.

return [
    'title' => 'Semesters',
    'summary' => 'Your semesters, and the grade points semester courses are graded with.',
    'sections' => [
        [
            'id' => 'semesters',
            'heading' => 'Semesters',
            'intro' => 'Set a class to run in semesters under Classes first, and give its courses credit hours. Open a semester to register courses, enter marks, publish results and issue its fees.',
            'items' => [
                [
                    'label' => 'Add Semester',
                    'text' => 'A name (Fall 2026) and its dates. Every class in semesters shares it.',
                ],
            ],
        ],
        [
            'id' => 'grade-points',
            'heading' => 'Grade points',
            'intro' => 'Marks out of 100 give a grade and points out of 4. Annual classes keep their own grading scales.',
            'items' => [
                [
                    'label' => 'Edit',
                    'text' => 'Change where each grade starts and its points. The 0-point grade is a fail. A published semester keeps the grades it was published with.',
                ],
            ],
        ],
    ],
];
