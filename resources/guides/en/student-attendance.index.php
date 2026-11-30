<?php

// Guide: Student Attendance. Labels match the screen exactly.

return [
    'title' => 'Student Attendance',
    'summary' => 'Mark a class for the day: everyone starts Present, tap the few who are not.',
    'sections' => [
        [
            'id' => 'mark',
            'heading' => 'Marking',
            'intro' => 'P present, A absent, L late, Lv leave.',
            'items' => [
                [
                    'label' => 'Save attendance',
                    'text' => 'Saves the day; saving again changes it.',
                ],
                [
                    'label' => 'Tell the parent',
                    'text' => 'Opens WhatsApp on your phone with the absence message typed in.',
                ],
                [
                    'label' => 'Month register',
                    'text' => 'The whole month for the class.',
                ],
            ],
        ],
    ],
];
