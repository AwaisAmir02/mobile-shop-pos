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
            ],
        ],
    ],
];
