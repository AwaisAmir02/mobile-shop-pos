<?php

// Guide: Classes. Labels match the screen exactly.

return [
    'title' => 'Classes',
    'summary' => 'Your classes, their sections, and who teaches each section.',
    'sections' => [
        [
            'id' => 'classes',
            'heading' => 'Classes',
            'intro' => 'Fees are set per class under Fee Setup.',
            'items' => [
                [
                    'label' => 'Add Class',
                    'text' => 'A name and, if it is split, its sections.',
                ],
                [
                    'label' => 'Teachers',
                    'text' => 'Staff from Payroll. A teacher whose role is "Only their own classes" sees just these.',
                ],
                [
                    'label' => 'Subjects',
                    'text' => 'What the section studies and who teaches each subject: the timetable and marks entry use it, and a subject teacher also sees the section.',
                ],
                [
                    'label' => 'Add Subject',
                    'text' => 'A subject and its pass mark %, for every paper of it.',
                ],
                [
                    'label' => 'Credit hours',
                    'text' => 'For a semester course: its code and credit hours. A course needs credit hours before students can register for it.',
                    'tool' => 'semesters',
                ],
                [
                    'label' => 'Semesters & GPA',
                    'text' => 'Choose it on a class to run it in semesters (a BS programme): students register their own courses each semester, get a GPA and CGPA, and are billed per semester instead of monthly. FA/FSc classes stay Annual.',
                    'tool' => 'semesters',
                ],
            ],
        ],
    ],
];
